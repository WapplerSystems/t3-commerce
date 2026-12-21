<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment\Sepa;

use WapplerSystems\Commerce\Invoice\SwissQrBill;

/** Rules of a SEPA mandate: IBAN of the payer, creditor identifier, mandate reference, the masked IBAN for texts. */
final class SepaMandate
{
    /** Countries of the SEPA scheme (IBAN prefixes); a debit from another account is refused in the checkout. */
    public const COUNTRIES = [
        'AD', 'AT', 'BE', 'BG', 'CH', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GB', 'GI', 'GR', 'HR', 'HU', 'IE',
        'IS', 'IT', 'LI', 'LT', 'LU', 'LV', 'MC', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'SM', 'VA',
        // dependent territories with their own IBAN prefix
        'AX', 'BL', 'GF', 'GG', 'GP', 'IM', 'JE', 'MF', 'MQ', 'PM', 'RE', 'YT',
    ];

    public static function normalizeIban(string $iban): string
    {
        return SwissQrBill::normalizeIban($iban);
    }

    /** Check digits right and a SEPA country. */
    public static function isValidIban(string $iban): bool
    {
        return SwissQrBill::isValidIban($iban) && in_array(substr($iban, 0, 2), self::COUNTRIES, true);
    }

    /**
     * Creditor identifier: country, two check digits, a three-character business code (ignored for the check), the
     * national id; the check digits are ISO 7064 mod 97-10 over national id + country + "00".
     */
    public static function isValidCreditorId(string $id): bool
    {
        if (!preg_match('/^([A-Z]{2})(\d{2})[A-Z0-9]{3}([A-Z0-9]{1,28})$/', $id, $m)) {
            return false;
        }
        $digits = '';
        foreach (str_split($m[3] . $m[1] . '00') as $char) {
            $digits .= ctype_alpha($char) ? (string)(ord($char) - 55) : $char;
        }
        return (98 - (int)bcmod($digits, '97')) === (int)$m[2];
    }

    /**
     * Mandate reference of an order: up to 35 characters from the SEPA character set; the order number, prefixed so
     * that references of different shops of one creditor do not collide.
     */
    public static function reference(string $orderNumber): string
    {
        $clean = strtoupper((string)preg_replace('/[^A-Za-z0-9\-]/', '', $orderNumber));
        return mb_substr('WSC-' . ($clean !== '' ? $clean : '0'), 0, 35);
    }

    /** "DE89 •••• •••• •••• •••• 00" – enough to recognise the account in a mail. */
    public static function maskIban(string $iban): string
    {
        $iban = self::normalizeIban($iban);
        if (strlen($iban) < 8) {
            return $iban;
        }
        $masked = substr($iban, 0, 4) . str_repeat('•', strlen($iban) - 6) . substr($iban, -2);
        return trim(implode(' ', mb_str_split($masked, 4)));
    }
}
