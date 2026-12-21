<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment\Sepa;

use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Invoice\InvoiceSettings;
use WapplerSystems\Commerce\Invoice\SwissQrBill;

/**
 * SEPA direct debit of the shop itself (site settings commerce.sepa.*): the creditor the customer authorizes and the
 * account the debits are collected to. Name and IBAN fall back to the invoice creditor.
 */
final readonly class SepaSettings
{
    public function __construct(
        /** creditor identifier (Gläubiger-Identifikationsnummer), e.g. DE98ZZZ09999999999 */
        public string $creditorId,
        public string $creditorName,
        public string $iban,
        /** optional; IBAN-only is fine within SEPA */
        public string $bic,
        /** days between the order and the earliest collection date – the pre-notification period */
        public int $leadDays,
    ) {}

    public static function fromSite(Site $site, ?int $languageId = null): self
    {
        $settings = \WapplerSystems\Commerce\Store\StoreSettings::of($site, $languageId);
        $get = static fn(string $key, mixed $default) => $settings->get('commerce.sepa.' . $key, $default);
        $invoice = InvoiceSettings::fromSite($site, $languageId);
        return new self(
            strtoupper((string)preg_replace('/\s+/', '', (string)$get('creditorId', ''))),
            trim((string)$get('creditorName', '')) ?: $invoice->creditorName,
            SwissQrBill::normalizeIban((string)$get('iban', '')) ?: $invoice->iban,
            strtoupper(trim((string)$get('bic', ''))),
            max(1, (int)$get('leadDays', 2)),
        );
    }

    /** Everything a mandate and an export need. */
    public function isComplete(): bool
    {
        return SepaMandate::isValidCreditorId($this->creditorId) && $this->creditorName !== '' && SwissQrBill::isValidIban($this->iban);
    }
}
