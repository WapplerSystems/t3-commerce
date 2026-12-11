<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Invoice;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Country\CountryProvider;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\View\ViewFactoryData;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\OrderRepository;

/**
 * The invoice of an order as a complete, printable HTML page (A4, print CSS; "Save as PDF" in the browser) in the
 * language of the order. Invoice number = order number, invoice date = order date. With a Swiss QR bill configured
 * and an invoice/prepayment order, a payment part (receipt + payment part with QR code) follows on its own page.
 * Template EXT:ws_commerce/Resources/Private/Templates/Invoice/Show.html; a site package overrides it with its own
 * template root path in the site setting "commerce.invoice.templateRootPath" (containing Invoice/Show.html).
 */
final readonly class InvoiceRenderer
{
    public function __construct(
        private ViewFactoryInterface $viewFactory,
        private OrderRepository $orders,
        private QrCodeRenderer $qrCodes,
        private CountryProvider $countryProvider,
        private LanguageServiceFactory $languageServiceFactory,
        private \Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher,
        private \WapplerSystems\Commerce\Refund\CreditMemoRepository $memos,
    ) {}

    /** @param array<string, mixed> $order */
    /**
     * @param bool $pdf for dompdf: embedded font, QR code as image, no toolbar
     * @param string $pdfUrl link to the ZUGFeRD PDF in the toolbar (screen only)
     */
    public function render(array $order, Site $site, ?ServerRequestInterface $request = null, bool $pdf = false, string $pdfUrl = '', ?array $memo = null): string
    {
        $creditNote = $memo !== null;
        $invoiceNumber = EInvoiceBuilder::invoiceNumber($order);
        $invoiceDate = (int)$order['crdate'];
        $items = null;
        if ($memo !== null) {
            ['order' => $order, 'items' => $items] = $this->memos->asDocument($order, $memo);
        }
        $language = $this->language($site, (int)$order['order_language']);
        // settings of the order language (store view): bank details, sender, invoice texts
        $invoice = InvoiceSettings::fromSite($site, $language->getLanguageId());
        $checkout = CheckoutSettings::fromSite($site, $language->getLanguageId());
        $qr = !$creditNote && in_array((string)$order['payment_provider'], ['invoice', 'prepayment'], true) && $order['payment_status'] !== 'paid' && $order['status'] !== 'canceled'
            ? SwissQrBill::forOrder($order, $invoice)
            : null;
        $paths = ['EXT:ws_commerce/Resources/Private/'];
        $custom = trim((string)\WapplerSystems\Commerce\Store\StoreSettings::of($site, $language->getLanguageId())->get('commerce.invoice.templateRootPath', ''));
        $view = $this->viewFactory->create(new ViewFactoryData(
            templateRootPaths: array_filter([$paths[0] . 'Templates/', $custom]),
            partialRootPaths: [$paths[0] . 'Partials/'],
            layoutRootPaths: [$paths[0] . 'Layouts/'],
            request: $request,
        ));
        $view->assignMultiple($this->eventDispatcher->dispatch(new Event\ModifyInvoiceVariablesEvent([
            'order' => $order,
            'items' => $items ?? $this->orders->findItems((int)$order['uid']),
            'taxLines' => json_decode((string)$order['tax_breakdown'], true) ?: [],
            'invoice' => $invoice,
            'checkout' => $checkout,
            'shopName' => $invoice->creditorName ?: ($checkout->mailFromName ?: (string)($site->getConfiguration()['websiteTitle'] ?? '')),
            'dueDate' => (int)$order['crdate'] + $invoice->paymentTermDays * 86400,
            'qr' => $qr,
            'qrSvg' => $qrSvg = ($qr !== null ? $this->qrCodes->svg($qr['payload']) : ''),
            'qrImage' => $qrSvg !== '' ? 'data:image/svg+xml;base64,' . base64_encode($qrSvg) : '',
            'pdf' => $pdf,
            'creditNote' => $creditNote,
            'creditNoteNumber' => (string)($memo['number'] ?? ''),
            'creditNoteDate' => (int)($memo['crdate'] ?? 0),
            'invoiceNumber' => $invoiceNumber,
            'invoiceDate' => $invoiceDate,
            'fontPath' => \TYPO3\CMS\Core\Utility\GeneralUtility::getFileAbsFileName('EXT:ws_commerce/Resources/Private/Fonts/'),
            'pdfUrl' => $pdfUrl,
            'countries' => $this->countries($language, [(string)$order['billing_country'], (string)$order['shipping_country']]),
            'languageKey' => $language->getTypo3Language(),
            'locale' => (string)$language->getLocale(),
            'htmlLang' => $language->getLocale()->getLanguageCode(),
        ], $order, $site))->getVariables());
        return $view->render('Invoice/Show');
    }

    /**
     * @param list<string> $codes
     * @return array<string, string>
     */
    private function countries(SiteLanguage $language, array $codes): array
    {
        $ls = $this->languageServiceFactory->createFromSiteLanguage($language);
        $result = [];
        foreach (array_filter($codes) as $code) {
            $country = $this->countryProvider->getByAlpha2IsoCode($code);
            $result[$code] = $country !== null ? ($ls->sL($country->getLocalizedNameLabel()) ?: $country->getName()) : $code;
        }
        return $result;
    }

    private function language(Site $site, int $id): SiteLanguage
    {
        try {
            return $site->getLanguageById($id);
        } catch (\InvalidArgumentException) {
            return $site->getDefaultLanguage();
        }
    }
}
