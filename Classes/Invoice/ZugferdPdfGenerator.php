<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Invoice;

use Dompdf\Dompdf;
use Dompdf\Options;
use horstoeko\zugferd\ZugferdDocumentPdfBuilder;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * ZUGFeRD / Factur-X invoice: the printable invoice rendered as PDF (dompdf, embedded DejaVu font) with the EN 16931
 * XML (profile EN 16931 / "COMFORT") embedded as factur-x.xml in a PDF/A-3 by horstoeko/zugferd. Readable by people
 * and by accounting software. XRechnung (pure XML) is offered separately.
 */
final readonly class ZugferdPdfGenerator
{
    public function __construct(
        private InvoiceRenderer $renderer,
        private EInvoiceBuilder $builder,
    ) {}

    /**
     * The invoice (or credit note) as PDF/A: with e-invoice on and complete seller data as ZUGFeRD / Factur-X (XML
     * embedded), else the same document as a plain PDF.
     *
     * @param array<string, mixed> $order
     */
    public function pdf(array $order, Site $site, ?array $memo = null): string
    {
        $dompdf = self::dompdf();
        $dompdf->loadHtml($this->renderer->render($order, $site, null, true, '', $memo), 'UTF-8');
        $dompdf->render();
        $dompdf->addInfo('Title', $memo !== null ? 'Credit note ' . $memo['number'] : 'Invoice ' . EInvoiceBuilder::invoiceNumber($order));
        if (!EInvoiceBuilder::isEnabledFor($site)) {
            return (string)$dompdf->output();
        }

        $builder = ZugferdDocumentPdfBuilder::fromPdfString($this->builder->build($order, $site, false, $memo), (string)$dompdf->output());
        $builder->generateDocument();
        return $builder->downloadString();
    }

    /** dompdf as the shop's documents use it: A4, Liberation Sans, no remote resources, font cache in var/. */
    public static function dompdf(): Dompdf
    {
        $options = new Options();
        $options->setDefaultFont('Liberation Sans');
        // font metrics cache outside the package (dompdf writes there)
        $fontCache = \TYPO3\CMS\Core\Core\Environment::getVarPath() . '/cache/data/wscommerce_dompdf/';
        \TYPO3\CMS\Core\Utility\GeneralUtility::mkdir_deep($fontCache);
        $options->setFontDir($fontCache);
        $options->setFontCache($fontCache);
        // no remote resources: everything the invoice needs is inline
        $options->setIsRemoteEnabled(false);
        $options->setChroot([dirname(__DIR__, 2) . '/Resources']);
        $options->setTempDir(sys_get_temp_dir());
        $dompdf = new Dompdf($options);
        $dompdf->setPaper('A4');
        return $dompdf;
    }

    /** XRechnung 3.0 (CII) as plain XML. */
    public function xrechnung(array $order, Site $site, ?array $memo = null): string
    {
        return $this->builder->build($order, $site, true, $memo)->getContent();
    }

    /** File name of an invoice document. */
    public static function fileName(array $order, string $extension, ?array $memo = null): string
    {
        $name = $memo !== null ? 'credit-note-' . $memo['number'] : 'invoice-' . EInvoiceBuilder::invoiceNumber($order);
        return preg_replace('/[^A-Za-z0-9_-]/', '_', $name) . '.' . $extension;
    }
}
