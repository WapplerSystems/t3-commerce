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
    ) {}

    public static function fromSite(Site $site): self
    {
        $settings = $site->getSettings();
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
        );
    }
}
