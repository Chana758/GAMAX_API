<?php

namespace App\Services;

use App\Exceptions\BakongException;
use App\Exceptions\BakongForbidden;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Talks to the Bakong Open API (https://api-bakong.nbc.gov.kh).
 * Answers are {responseCode: 0 = ok | 1 = error, errorCode, responseMessage, data}.
 *
 * "Not paid yet" and "Bakong did not answer" are kept apart on purpose: some
 * libraries report a refused token or a blocked IP as "unpaid", which would hide
 * the problem until every order is cancelled. Here they throw a BakongException.
 *
 * Bakong allows 100 requests per day: every request is counted (see spend()).
 */
class BakongClient
{
    // Bakong errorCode 1: transaction (MD5) not found; 3: the transaction failed. Both = not paid
    private const NOT_PAID = [1, 3];

    // check_transaction_by_md5_list takes at most 50 MD5s
    public const BATCH_SIZE = 50;

    private const CALLS_KEY = 'bakong:calls';

    public function enabled(): bool
    {
        return \App\Support\ShopRules::bakongEnabled();
    }

    /**
     * POST /v1/check_transaction_by_md5
     * null = not paid yet; otherwise the transaction:
     * [hash, fromAccountId, toAccountId, currency, amount, description, createdDateMs, acknowledgedDateMs, ...]
     * $priority: may use the reserved requests (last checks, staff tools).
     */
    public function transactionByMd5(string $md5, bool $priority = false): ?array
    {
        $json = $this->post('/v1/check_transaction_by_md5', ['md5' => $md5], $priority);

        if (($json['responseCode'] ?? null) === 0 && is_array($json['data'] ?? null)) {
            return $json['data'];
        }

        if (in_array((int) ($json['errorCode'] ?? 0), self::NOT_PAID, true)) {
            return null;
        }

        throw new BakongException('Bakong: ' . ($json['responseMessage'] ?? 'unexpected answer') . ' (errorCode ' . ($json['errorCode'] ?? '?') . ')');
    }

    /**
     * POST /v1/check_transaction_by_md5_list: up to 50 QRs in ONE request.
     * Returns [md5 => null (not paid) | array (paid: the transaction, or [] when Bakong
     * only said "SUCCESS" without the details)].
     */
    public function transactionsByMd5List(array $md5s, bool $priority = false): array
    {
        $md5s = array_values(array_unique($md5s));
        if (count($md5s) > self::BATCH_SIZE) {
            throw new \InvalidArgumentException('Bakong checks at most ' . self::BATCH_SIZE . ' QRs per request.');
        }

        $json = $this->post('/v1/check_transaction_by_md5_list', $md5s, $priority);
        $result = array_fill_keys($md5s, null);

        if (($json['responseCode'] ?? null) === 0 && is_array($json['data'] ?? null)) {
            foreach ($json['data'] as $item) {
                $md5 = is_array($item) ? ($item['md5'] ?? null) : null;
                if ($md5 && array_key_exists($md5, $result) && strtoupper((string) ($item['status'] ?? '')) === 'SUCCESS') {
                    $result[$md5] = is_array($item['data'] ?? null) ? $item['data'] : [];
                }
            }

            return $result;
        }

        if (in_array((int) ($json['errorCode'] ?? 0), self::NOT_PAID, true)) {
            return $result;
        }

        throw new BakongException('Bakong: ' . ($json['responseMessage'] ?? 'unexpected answer') . ' (errorCode ' . ($json['errorCode'] ?? '?') . ')');
    }

    /** POST /v1/check_bakong_account: does this account ID exist? */
    public function accountExists(string $accountId): bool
    {
        $json = $this->post('/v1/check_bakong_account', ['accountId' => $accountId], true);

        return ($json['responseCode'] ?? null) === 0;
    }

    /** When the token stops working (it is a JWT with an "exp" date), or null if unknown. */
    public function tokenExpiresAt(): ?Carbon
    {
        $parts = explode('.', (string) config('bakong.token'));
        if (count($parts) !== 3) {
            return null;
        }

        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);

        return isset($payload['exp']) ? Carbon::createFromTimestamp((int) $payload['exp']) : null;
    }

    /** Requests sent to Bakong in the last 24 hours (the shop's own count). */
    public function callsLast24Hours(): int
    {
        return count($this->recentCalls());
    }

    /** Automatic checks still allowed now (the reserve left out). */
    public function canCheckAutomatically(): bool
    {
        $limit = (int) config('bakong.daily_limit', 100);

        return $limit <= 0 || $this->callsLast24Hours() < $limit - $this->reserve($limit);
    }

    private function post(string $path, array $body, bool $priority): array
    {
        if (blank(config('bakong.token'))) {
            throw new BakongException('Bakong: BAKONG_TOKEN is not set in .env.');
        }

        $this->spend($priority);

        try {
            $response = Http::baseUrl(config('bakong.base_url'))
                ->withToken((string) config('bakong.token'))
                // Some servers wait on IPv6 until the timeout: ask over IPv4 (curl on the command line picks the fast one by itself)
                ->withOptions(['force_ip_resolve' => 'v4'])
                ->acceptJson()
                ->connectTimeout(max((int) config('bakong.connect_timeout', 10), 1))
                ->timeout(max((int) config('bakong.timeout', 10), 1))
                ->post($path, $body);
        } catch (ConnectionException $e) {
            throw new BakongException('Bakong: no answer (' . $e->getMessage() . ').', previous: $e);
        }

        return $this->json($response);
    }

    /**
     * Count one request, or refuse it when the daily limit would be passed.
     * Counted over any 24 hours (not per calendar day): whenever Bakong resets
     * its counter, the shop can never have sent more than the limit that day.
     */
    private function spend(bool $priority): void
    {
        $limit = (int) config('bakong.daily_limit', 100);
        if ($limit <= 0) {
            return;
        }

        $allowed = $limit - ($priority ? 0 : $this->reserve($limit));

        try {
            $ok = Cache::lock('bakong:calls-lock', 5)->block(5, function () use ($allowed) {
                $calls = $this->recentCalls();
                if (count($calls) >= $allowed) {
                    return false;
                }
                $calls[] = now()->timestamp;
                Cache::put(self::CALLS_KEY, $calls, now()->addDays(2));

                return true;
            });
        } catch (LockTimeoutException $e) {
            throw new BakongException('Bakong: busy, try again in a moment.', previous: $e);
        }

        if (! $ok) {
            throw new BakongException(
                "Bakong: the shop's daily limit of {$limit} requests is used up"
                . ($priority ? '' : ' for automatic checks') . '. Checks start again as the oldest requests pass 24 hours.'
            );
        }
    }

    private function reserve(int $limit): int
    {
        return max(0, min((int) config('bakong.reserve', 10), $limit - 1));
    }

    private function recentCalls(): array
    {
        $since = now()->timestamp - 86400;

        return array_values(array_filter((array) Cache::get(self::CALLS_KEY, []), fn ($t) => (int) $t > $since));
    }

    private function json(Response $response): array
    {
        if ($response->status() === 403) {
            throw new BakongForbidden(
                'Bakong refused the request (HTTP 403). Check that this server has a Cambodian IP address '
                . '(the MD5 list alone being refused is handled: each QR is then checked on its own).'
            );
        }
        if ($response->status() === 401) {
            throw new BakongException('Bakong refused the request (HTTP 401). Check BAKONG_TOKEN (it expires after ~90 days).');
        }

        if ($response->status() === 429) {
            throw new BakongException('Bakong: too many requests (daily limit reached on their side).');
        }

        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            throw new BakongException("Bakong: unexpected answer (HTTP {$response->status()}).");
        }

        return $json;
    }
}