<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Builds a dynamic Individual / Solo KHQR for a Bakong account.
 *
 * Individual KHQR:
 * - Merchant Account Information: Tag 29
 * - Subtag 00: Bakong Account ID (e.g. name@aclb, or ACLEDA's shared "khqr@aclb")
 * - Subtag 01: the bank account number, and subtag 02: the bank. Required when the ID is a
 *   shared one like "khqr@aclb": without them ACLEDA refuses the QR and other banks' money
 *   does not reach the shop's account (BAKONG_ACCOUNT_INFO / BAKONG_ACQUIRING_BANK).
 *
 * The QR includes amount, currency, bill number and expiry timestamp.
 * CRC-16/CCITT-FALSE is used for the final checksum.
 */
class Khqr
{
    public const CURRENCY_CODES = [
        'USD' => '840',
        'KHR' => '116',
    ];

    /**
     * @param array{
     *     account_id: string,
     *     account_information?: ?string,
     *     acquiring_bank?: ?string,
     *     merchant_name: string,
     *     merchant_city: string,
     *     currency: string,
     *     amount: float|int,
     *     bill_number?: ?string,
     *     created_at_ms?: int,
     *     expires_at_ms: int
     * } $data
     *
     * @return array{qr: string, md5: string}
     */
    public static function individual(array $data): array
    {
        $currency = strtoupper(trim($data['currency']));

        if (!isset(self::CURRENCY_CODES[$currency])) {
            throw new InvalidArgumentException(
                "KHQR currency must be USD or KHR, got {$currency}."
            );
        }

        $account = trim($data['account_id']);

        if (
            !preg_match('/^[^@\s]+@[^@\s]+$/', $account) ||
            strlen($account) > 32
        ) {
            throw new InvalidArgumentException(
                'The Bakong account ID must look like name@bank (max 32 characters).'
            );
        }

        $amount = self::amount($data['amount'], $currency);

        $created = $data['created_at_ms']
            ?? (int) floor(microtime(true) * 1000);

        $expires = (int) $data['expires_at_ms'];

        if ($expires <= $created) {
            throw new InvalidArgumentException(
                'KHQR expiry must be later than its creation time.'
            );
        }

        $billNumber = isset($data['bill_number'])
            ? mb_substr(trim($data['bill_number']), 0, 25)
            : null;

        /*
         * Tag 29:
         *   00 = Bakong Account ID
         *   01 = bank account number (when set)
         *   02 = acquiring bank (when set)
         *
         * Keep 01 and 02 for a shared ID such as "khqr@aclb": they say whose account it is.
         */
        $info = trim((string) ($data['account_information'] ?? ''));
        $bank = trim((string) ($data['acquiring_bank'] ?? ''));

        $merchantAccount = self::field('00', $account)
            . ($info !== '' ? self::field('01', self::clip($info, 32)) : '')
            . ($bank !== '' ? self::field('02', self::clip($bank, 32)) : '');

        /*
         * Build KHQR payload.
         */
        $payload = self::field('00', '01')
            . self::field('01', '12')
            . self::field('29', $merchantAccount)
            . self::field('52', '5999')
            . self::field('53', self::CURRENCY_CODES[$currency])
            . self::field('54', $amount)
            . self::field('58', 'KH')
            . self::field(
                '59',
                self::clip($data['merchant_name'], 25)
            )
            . self::field(
                '60',
                self::clip($data['merchant_city'], 15)
            )
            . (
                $billNumber !== null && $billNumber !== ''
                    ? self::field(
                        '62',
                        self::field('01', $billNumber)
                    )
                    : ''
            )
            . self::field(
                '99',
                self::field('00', (string) $created)
                . self::field('01', (string) $expires)
            )
            . '6304';

        /*
         * Generate CRC16 checksum.
         */
        $qr = $payload . self::crc16($payload);

        return [
            'qr' => $qr,
            'md5' => md5($qr),
        ];
    }

    /**
     * CRC-16/CCITT-FALSE
     *
     * Polynomial: 0x1021
     * Initial value: 0xFFFF
     * Output: 4 uppercase hexadecimal characters.
     */
    public static function crc16(string $data): string
    {
        $crc = 0xFFFF;

        $length = strlen($data);

        for ($i = 0; $i < $length; $i++) {
            $crc ^= ord($data[$i]) << 8;

            for ($bit = 0; $bit < 8; $bit++) {
                if ($crc & 0x8000) {
                    $crc = ($crc << 1) ^ 0x1021;
                } else {
                    $crc <<= 1;
                }

                $crc &= 0xFFFF;
            }
        }

        return sprintf('%04X', $crc);
    }

    /**
     * Check whether the QR CRC16 is valid.
     */
    public static function isValid(string $qr): bool
    {
        if (strlen($qr) <= 8) {
            return false;
        }

        $payload = substr($qr, 0, -4);
        $checksum = strtoupper(substr($qr, -4));

        return str_ends_with($payload, '6304')
            && self::crc16($payload) === $checksum;
    }

    /**
     * Format transaction amount.
     *
     * KHR: no decimal places.
     * USD: maximum 2 decimal places.
     */
    private static function amount(
        float|int $amount,
        string $currency
    ): string {
        if (!is_finite((float) $amount) || $amount <= 0) {
            throw new InvalidArgumentException(
                'The KHQR amount must be more than 0.'
            );
        }

        if ($currency === 'KHR') {
            return (string) (int) round($amount);
        }

        return rtrim(
            rtrim(number_format($amount, 2, '.', ''), '0'),
            '.'
        );
    }

    /**
     * Build EMVCo TLV field.
     *
     * Format: TAG + LENGTH + VALUE
     */
    private static function field(
        string $tag,
        string $value
    ): string {
        $length = strlen($value);

        if ($length > 99) {
            throw new InvalidArgumentException(
                "KHQR field {$tag} is too long ({$length} characters)."
            );
        }

        return $tag
            . str_pad((string) $length, 2, '0', STR_PAD_LEFT)
            . $value;
    }

    /**
     * KHQR text fields:
     * ASCII only, trimmed and limited to the allowed length.
     */
    private static function clip(
        string $text,
        int $max
    ): string {
        $ascii = trim(
            preg_replace('/[^\x20-\x7E]/', '', $text)
        );

        return substr(
            $ascii !== '' ? $ascii : 'GAMMAX',
            0,
            $max
        );
    }
}