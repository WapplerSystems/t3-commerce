<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Invoice\Event;

use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Variables of the invoice template before rendering: add own values (logo URL, customer number from an ERP), change
 * the due date or remove the QR bill ("qr" = null, "qrSvg" = '').
 */
final class ModifyInvoiceVariablesEvent
{
    /** @param array<string, mixed> $variables */
    public function __construct(
        private array $variables,
        public readonly array $order,
        public readonly Site $site,
    ) {}

    /** @return array<string, mixed> */
    public function getVariables(): array
    {
        return $this->variables;
    }

    /** @param array<string, mixed> $variables */
    public function setVariables(array $variables): void
    {
        $this->variables = $variables;
    }
}
