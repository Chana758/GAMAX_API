<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Builds a KHQR string (EMVCo merchant-presented QR, NBC KHQR specification) for
 * an individual Bakong account, with the amount, the bill number and an expiry.
 * Any Bakong member app (ABA, ACLEDA, Wing...) can scan it.
 *
 * Each field is TAG (2 digits) + LENGTH (2 digits) + VALUE; the string ends with
 * tag 63 = CRC-16/CCITT-FALSE of everything before it (including "6304").
 * The MD5 of the whole string is how Bakong finds the payment later.
 */
class Khqr
{
    public const CURRENCY_CODES = ['USD' => '840', 'KHR' => '116'];

    /**
     * @param  array{account_id: string, account_information?: ?string, acquiring_bank?: ?string,
     *               merchant_name: string, merchant_city: string,
     *               currency: string, amount: float|int, bill_number?: ?string,
     *               created_at_ms?: int, expires_at_ms: int}  $data
     * @return array{qr: string, md5: string}
     */
    public static function individual(array $data): array
    {
        $currency = strtoupper($data['currency']);
        if (! isset(self::CURRENCY_CODES[$currency])) {
            throw new InvalidArgumentException("KHQR currency must be USD or KHR, got {$currency}.");
        }

        $account = trim($data['account_id']);
        if (! preg_match('/^[^@\s]+@[^@\s]+$/', $account) || strlen($account) > 32) {
            throw new InvalidArgumentException('The Bakong account ID must look like name@bank (max 32 characters).');
        }

        $amount = self::amount($data['amount'], $currency);
        $created = $data['created_at_ms'] ?? (int) floor(microtime(true) * 1000);
        $billNumber = isset($data['bill_number']) ? mb_substr(trim($data['bill_number']), 0, 25) : null;

        // Individual account: Bakong ID, then (bank accounts) the account number and the bank
        $info = trim((string) ($data['account_information'] ?? ''));
        $bank = trim((string) ($data['acquiring_bank'] ?? ''));
        $merchantAccount = self::field('00', $account)
            . ($info !== '' ? self::field('01', self::clip($info, 32)) : '')
            . ($bank !== '' ? self::field('02', self::clip($bank, 32)) : '');

        $payload = self::field('00', '01')                               // payload format
            . self::field('01', '12')                                      // 12 = dynamic (has an amount)
            . self::field('29', $merchantAccount)                          // individual account
            . self::field('52', '5999')                                    // merchant category
            . self::field('53', self::CURRENCY_CODES[$currency])
            . self::field('54', $amount)
            . self::field('58', 'KH')
            . self::field('59', self::clip($data['merchant_name'], 25))
            . self::field('60', self::clip($data['merchant_city'], 15))
            . ($billNumber ? self::field('62', self::field('01', $billNumber)) : '')
            . self::field('99', self::field('00', (string) $created) . self::field('01', (string) $data['expires_at_ms']))
            . '6304';

        $qr = $payload . self::crc16($payload);

        return ['qr' => $qr, 'md5' => md5($qr)];
    }

    /** CRC-16/CCITT-FALSE (poly 0x1021, start 0xFFFF), 4 uppercase hex digits. */
    public static function crc16(string $data): string
    {
        $crc = 0xFFFF;
        $length = strlen($data);

        for ($i = 0; $i < $length; $i++) {
            $crc ^= ord($data[$i]) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
                $crc &= 0xFFFF;
            }
        }

        return sprintf('%04X', $crc);
    }

    /** True when the last 4 characters are the right checksum. */
    public static function isValid(string $qr): bool
    {
        return strlen($qr) > 8 && str_ends_with(substr($qr, 0, -4), '6304')
            && self::crc16(substr($qr, 0, -4)) === strtoupper(substr($qr, -4));
    }

    /** Riel has no decimals; dollars at most 2 ("25", "1.5", "2599.99"). */
    private static function amount(float|int $amount, string $currency): string
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('The KHQR amount must be more than 0.');
        }

        if ($currency === 'KHR') {
            return (string) (int) round($amount);
        }

        return rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');
    }

    private static function field(string $tag, string $value): string
    {
        $length = strlen($value);
        if ($length > 99) {
            throw new InvalidArgumentException("KHQR field {$tag} is too long ({$length} characters).");
        }

        return $tag . str_pad((string) $length, 2, '0', STR_PAD_LEFT) . $value;
    }

    /** KHQR text fields: plain ASCII, cut to the allowed length. */
    private static function clip(string $text, int $max): string
    {
        $ascii = trim(preg_replace('/[^\x20-\x7E]/', '', $text));

        return substr($ascii !== '' ? $ascii : 'GAMMAX', 0, $max);
    }
}
