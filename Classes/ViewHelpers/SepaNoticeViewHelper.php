<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ViewHelpers;

use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;
use WapplerSystems\Commerce\Command\SepaExportCommand;
use WapplerSystems\Commerce\Payment\Provider\SepaDebitProvider;
use WapplerSystems\Commerce\Payment\Sepa\SepaMandate;
use WapplerSystems\Commerce\Payment\Sepa\SepaSettings;

/**
 * Mandate and pre-notification of an order paid by the shop's SEPA direct debit, for confirmation page, mail, account
 * and invoice: creditor, creditor id, mandate reference, masked IBAN and the earliest collection date. Empty for other
 * orders. The creditor comes from the order's site (also in the backend and in mails sent from the CLI).
 *
 *     <f:variable name="sepa" value="{commerce:sepaNotice(order: order)}" />
 *     <f:if condition="{sepa}">… {sepa.creditorName} {sepa.creditorId} {sepa.reference} {sepa.iban} {sepa.date} …</f:if>
 */
final class SepaNoticeViewHelper extends AbstractViewHelper
{
    public function initializeArguments(): void
    {
        $this->registerArgument('order', 'array', 'Order row', true);
    }

    /** @return array{creditorName: string, creditorId: string, reference: string, iban: string, holder: string, date: int}|array{} */
    public function render(): array
    {
        $order = (array)$this->arguments['order'];
        if (($order['payment_provider'] ?? '') !== SepaDebitProvider::IDENTIFIER || (string)($order['sepa_iban'] ?? '') === '') {
            return [];
        }
        try {
            $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier((string)($order['site'] ?? ''));
        } catch (SiteNotFoundException) {
            return [];
        }
        $settings = SepaSettings::fromSite($site, (int)($order['order_language'] ?? 0));
        $mandateDate = (int)($order['sepa_mandate_date'] ?? 0) ?: (int)($order['crdate'] ?? time());
        $date = SepaExportCommand::workingDays((new \DateTimeImmutable('@' . $mandateDate))->setTimezone(new \DateTimeZone(date_default_timezone_get())), $settings->leadDays);
        return [
            'creditorName' => $settings->creditorName,
            'creditorId' => $settings->creditorId,
            'reference' => (string)($order['sepa_mandate_reference'] ?? ''),
            'iban' => SepaMandate::maskIban((string)$order['sepa_iban']),
            'holder' => (string)($order['sepa_account_holder'] ?? ''),
            'date' => $date->getTimestamp(),
        ];
    }
}
