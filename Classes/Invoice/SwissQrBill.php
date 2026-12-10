<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Invoice;

/**
 * Swiss QR bill (Swiss Payment Standards, "Implementation Guidelines QR-bill" version 2.3, structured addresses).
 *
 * - QR-IBAN (institution id 30000–31999) → reference type QRR: 26 digits from the order number + check digit
 *   (modulo 10 recursive).
 * - Ordinary IBAN → reference type SCOR: ISO 11649 creditor reference "RF" + check digits + order number.
 * Only CHF/EUR and IBANs from CH/LI; everything else gives no payment part.
 */
final class SwissQrBill
{
    /**
     * Data for the payment part, or null if the order cannot be paid by QR bill (currency, IBAN, amount).
     *
     * @param array<string, mixed> $order order row
     * @return array{payload: string, iban: string, referenceType: string, reference: string, referenceFormatted: string, amount: string, amountFormatted: string, currency: string, creditor: list<string>, debtor: list<string>, message: string}|null
     */
    public static function forOrder(array $order, InvoiceSettings $settings): ?array
    {
        $currency = strtoupper((string)$order['currency']);
        if (!$settings->qrBill || !in_array($currency, ['CHF', 'EUR'], true) || !self::isValidIban($settings->iban)
            || !in_array(substr($settings->iban, 0, 2), ['CH', 'LI'], true) || $settings->creditorName === '') {
            return null;
        }
        $amount = number_format((float)$order['grand_total'], 2, '.', '');
        if (bccomp($amount, '0.01', 2) < 0 || bccomp($amount, '999999999.99', 2) > 0) {
            return null;
        }
        $number = (string)$order['order_number'];
        if (self::isQrIban($settings->iban)) {
            $referenceType = 'QRR';
            $reference = self::qrReference($number);
        } else {
            $referenceType = 'SCOR';
            $reference = self::creditorReference($number);
        }
        $debtorCountry = strtoupper((string)$order['billing_country']);
        $debtorName = trim(((string)$order['billing_company'] !== '' ? $order['billing_company'] . ', ' : '') . $order['billing_first_name'] . ' ' . $order['billing_last_name']);
        $lines = [
            'SPC', '0200', '1', $settings->iban,
            'S', self::clip($settings->creditorName, 70), self::clip($settings->creditorStreet, 70), self::clip($settings->creditorBuildingNumber, 16),
            self::clip($settings->creditorZip, 16), self::clip($settings->creditorCity, 35), $settings->creditorCountry,
            // ultimate creditor: reserved, empty
            '', '', '', '', '', '', '',
            $amount, $currency,
            'S', self::clip($debtorName, 70), self::clip((string)$order['billing_street'], 70), '',
            self::clip((string)$order['billing_zip'], 16), self::clip((string)$order['billing_city'], 35), $debtorCountry,
            $referenceType, $reference,
            self::clip($number, 140),
            'EPD',
        ];
        return [
            'payload' => implode("\n", array_map(self::clean(...), $lines)),
            'iban' => trim(chunk_split($settings->iban, 4, ' ')),
            'referenceType' => $referenceType,
            'reference' => $reference,
            'referenceFormatted' => $referenceType === 'QRR'
                ? substr($reference, 0, 2) . ' ' . trim(chunk_split(substr($reference, 2), 5, ' '))
                : trim(chunk_split($reference, 4, ' ')),
            'amount' => $amount,
            // style guide: space as thousands separator, point as decimal separator
            'amountFormatted' => number_format((float)$amount, 2, '.', ' '),
            'currency' => $currency,
            'creditor' => array_values(array_filter([$settings->creditorName, trim($settings->creditorStreet . ' ' . $settings->creditorBuildingNumber), trim($settings->creditorZip . ' ' . $settings->creditorCity)])),
            'debtor' => array_values(array_filter([$debtorName, (string)$order['billing_street'], trim($order['billing_zip'] . ' ' . $order['billing_city'])])),
            'message' => $number,
        ];
    }

    public static function normalizeIban(string $iban): string
    {
        return strtoupper((string)preg_replace('/\s+/', '', $iban));
    }

    public static function isValidIban(string $iban): bool
    {
        if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban)) {
            return false;
        }
        return self::mod97(substr($iban, 4) . substr($iban, 0, 4)) === 1;
    }

    /** QR-IBAN: institution id (positions 5–9) 30000–31999. */
    public static function isQrIban(string $iban): bool
    {
        $iid = (int)substr($iban, 4, 5);
        return in_array(substr($iban, 0, 2), ['CH', 'LI'], true) && $iid >= 30000 && $iid <= 31999;
    }

    /** 27-digit QR reference: digits of the order number, left-padded to 26, plus check digit (modulo 10 recursive). */
    public static function qrReference(string $orderNumber): string
    {
        $digits = substr(str_pad((string)preg_replace('/\D/', '', $orderNumber), 26, '0', STR_PAD_LEFT), -26);
        return $digits . self::mod10Recursive($digits);
    }

    public static function mod10Recursive(string $digits): int
    {
        $table = [0, 9, 4, 6, 8, 2, 7, 1, 3, 5];
        $carry = 0;
        foreach (str_split($digits) as $digit) {
            $carry = $table[($carry + (int)$digit) % 10];
        }
        return (10 - $carry) % 10;
    }

    /** ISO 11649 creditor reference: RF + check digits + up to 21 letters/digits of the order number. */
    public static function creditorReference(string $orderNumber): string
    {
        $body = substr((string)preg_replace('/[^A-Z0-9]/', '', strtoupper($orderNumber)), 0, 21) ?: '0';
        $check = 98 - self::mod97($body . 'RF00');
        return 'RF' . str_pad((string)$check, 2, '0', STR_PAD_LEFT) . $body;
    }

    /** Letters A–Z as 10–35, then modulo 97 in chunks (no bcmath needed for long numbers). */
    private static function mod97(string $value): int
    {
        $numeric = '';
        foreach (str_split($value) as $char) {
            $numeric .= ctype_alpha($char) ? (string)(ord($char) - 55) : $char;
        }
        $rest = 0;
        foreach (str_split($numeric, 7) as $chunk) {
            $rest = (int)($rest . $chunk) % 97;
        }
        return $rest;
    }

    /** The QR code may not contain line breaks inside a field; trim and collapse whitespace. */
    private static function clean(string $value): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $value));
    }

    private static function clip(string $value, int $length): string
    {
        return mb_substr(self::clean($value), 0, $length);
    }
}
