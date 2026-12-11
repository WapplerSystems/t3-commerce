<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Invoice;

use TYPO3\CMS\Core\Site\Entity\Site;

/** Invoice settings of a site ("commerce.invoice.*"): sender/creditor, Swiss QR bill, payment term, footer. */
final readonly class InvoiceSettings
{
    public function __construct(
        public string $creditorName = '',
        public string $creditorStreet = '',
        public string $creditorBuildingNumber = '',
        public string $creditorZip = '',
        public string $creditorCity = '',
        public string $creditorCountry = 'CH',
        public string $iban = '',
        public bool $qrBill = false,
        public int $paymentTermDays = 30,
        public string $footer = '',
        /** VAT number of the seller (BT-31), e.g. CHE-123.456.789 MWST or DE123456789 */
        public string $vatId = '',
        public string $contactName = '',
        public string $contactPhone = '',
        /** e-mail of the seller contact and electronic address; empty: the shop e-mail */
        public string $contactEmail = '',
        /** ZUGFeRD PDF with embedded XML instead of / next to the HTML invoice */
        public bool $eInvoice = false,
        public bool $attachToConfirmation = false,
    ) {}

    /** @param int|null $languageId language (store view) whose overrides apply; null = of the current store */
    public static function fromSite(Site $site, ?int $languageId = null): self
    {
        $settings = \WapplerSystems\Commerce\Store\StoreSettings::of($site, $languageId);
        $get = static fn(string $key, mixed $default) => $settings->get('commerce.invoice.' . $key, $default);
        return new self(
            trim((string)$get('creditorName', '')),
            trim((string)$get('creditorStreet', '')),
            trim((string)$get('creditorBuildingNumber', '')),
            trim((string)$get('creditorZip', '')),
            trim((string)$get('creditorCity', '')),
            strtoupper(trim((string)$get('creditorCountry', 'CH'))) ?: 'CH',
            SwissQrBill::normalizeIban((string)$get('iban', '')),
            (bool)$get('qrBill', false),
            max(0, (int)$get('paymentTermDays', 30)),
            (string)$get('footer', ''),
            trim((string)$get('vatId', '')),
            trim((string)$get('contactName', '')),
            trim((string)$get('contactPhone', '')),
            trim((string)$get('contactEmail', '')),
            (bool)$get('eInvoice', false),
            (bool)$get('attachToConfirmation', false),
        );
    }
}
