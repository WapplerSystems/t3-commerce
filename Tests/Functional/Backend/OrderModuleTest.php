<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Backend;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Backend\Module\ModuleRegistry;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use WapplerSystems\Commerce\Controller\Backend\OrderModuleController;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Backend order module actions: list/export buttons, CSV export (header, filters, formula neutralisation),
 * item export, show/invoice/PDF/XRechnung rendering and resend confirmation mail behaviour.
 */
final class OrderModuleTest extends CommerceTestCase
{
    private ModuleRegistry $moduleRegistry;
    private Router $router;

    /** invoice data as on the demo shop (fictitious creditor), e-invoice on */
    protected function siteSettings(): array
    {
        return ['invoice' => [
            'creditorName' => 'Commerce Demo',
            'creditorStreet' => 'Musterstrasse',
            'creditorBuildingNumber' => '1',
            'creditorZip' => '8000',
            'creditorCity' => 'Zürich',
            'creditorCountry' => 'CH',
            'qrBill' => true,
            'iban' => 'CH44 3199 9123 0008 8901 2',
            'paymentTermDays' => 30,
            'vatId' => 'CHE-123.456.788 MWST',
            'contactName' => 'Shop-Team',
            'contactPhone' => '+41 44 000 00 00',
            'eInvoice' => true,
        ]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        $this->moduleRegistry = $this->get(ModuleRegistry::class);
        $this->router = $this->get(Router::class);
    }

    private function call(array $params, string $method = 'GET'): ResponseInterface
    {
        $module = $this->moduleRegistry->getModule('commerce_orders');
        $route = $this->router->getRoute('commerce_orders');

        $request = (new ServerRequest('https://shop.example.com/typo3/module/commerce/orders', $method))
            ->withQueryParams(['id' => $params['id']])
            ->withParsedBody($method === 'POST' ? $params : null)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('module', $module)
            ->withAttribute('route', $route)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams([
                'HTTPS' => 'on',
                'HTTP_HOST' => 'shop.example.com',
                'SCRIPT_NAME' => '/typo3/index.php',
            ]));
        if ($method === 'GET') {
            $request = $request->withQueryParams($params);
        }
        $GLOBALS['TYPO3_REQUEST'] = $request;

        return $this->get(OrderModuleController::class)->handleRequest($request);
    }

    /** @return list<string> non-empty lines of a CSV string */
    private function csvLines(string $csv): array
    {
        return array_values(array_filter(explode("\n", $csv), static fn(string $line) => $line !== ''));
    }

    #[Test]
    public function listActionHasExportButtons(): void
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1]);
        $html = (string)$this->call(['id' => (int)$order['pid']])->getBody();

        self::assertTrue(str_contains($html, 'value="export"'), 'list has export button');
        self::assertTrue(str_contains($html, 'value="exportItems"'), 'list has item export button');
    }

    #[Test]
    public function exportCsvHasHeaderOneLinePerOrderAndCorrectContentType(): void
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1]);
        $pid = (int)$order['pid'];
        $conn = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');
        $count = (int)$conn->count('uid', 'tx_wscommerce_order', ['pid' => $pid, 'deleted' => 0]);

        $response = $this->call(['id' => $pid, 'action' => 'export', 'status' => '', 'payment' => '', 'search' => ''], 'POST');
        $csv = (string)$response->getBody();
        $lines = $this->csvLines($csv);

        self::assertSame(1 + $count, count($lines), 'export: csv header + one line per order');
        self::assertTrue(str_starts_with($csv, "\xEF\xBB\xBForder_number;"), 'export: CSV starts with BOM and order_number header');
        self::assertTrue(str_starts_with($response->getHeaderLine('Content-Type'), 'text/csv'), 'export: content type is text/csv');
        self::assertTrue(str_contains($response->getHeaderLine('Content-Disposition'), 'attachment'), 'export: response has attachment disposition');
        self::assertTrue((bool)preg_match('/;\d+\.\d\d;/', $csv), 'export: amounts with dot, 2 places');
    }

    #[Test]
    public function exportCsvNeutralizesFormulaInjection(): void
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1]);
        $conn = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');
        $conn->update(
            'tx_wscommerce_order',
            ['billing_last_name' => '=HYPERLINK("http://x")'],
            ['uid' => (int)$order['uid']]
        );

        $response = $this->call(['id' => (int)$order['pid'], 'action' => 'export', 'status' => '', 'payment' => '', 'search' => ''], 'POST');
        $csv = (string)$response->getBody();

        self::assertTrue(str_contains($csv, "\"'=HYPERLINK(\"\"http://x\"\")\""), 'export: formula neutralized (quoted and escaped)');
        self::assertFalse(str_contains($csv, ';=HYPERLINK'), 'export: no raw formula prefix');
    }

    #[Test]
    public function exportRespectsStatusAndSearchFilter(): void
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1]);
        $response = $this->call([
            'id' => (int)$order['pid'],
            'action' => 'export',
            'status' => 'completed',
            'payment' => '',
            'search' => $order['order_number'],
        ], 'POST');
        $filtered = count($this->csvLines((string)$response->getBody())) - 1;
        // placed order has status "new", so filtering for "completed" yields no data rows
        self::assertSame(0, $filtered, 'export respects filter (0)');
    }

    #[Test]
    public function itemExportHasOneRowPerItem(): void
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1, 'DEMO-MUEHLE-01' => 1]);
        $orders = $this->get(OrderRepository::class);
        $items = count($orders->findItems((int)$order['uid']));

        $response = $this->call([
            'id' => (int)$order['pid'],
            'action' => 'exportItems',
            'status' => '',
            'payment' => '',
            'search' => $order['order_number'],
        ], 'POST');
        $itemLines = $this->csvLines((string)$response->getBody());

        self::assertSame(1 + $items, count($itemLines), 'item export: one row per item');
        self::assertTrue(str_contains($itemLines[0], ';sku;title;'), 'item export: header contains sku and title columns');
    }

    #[Test]
    public function showActionLinksInvoiceAndHasResendButton(): void
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1]);
        $html = (string)$this->call(['id' => (int)$order['pid'], 'action' => 'show', 'order' => (int)$order['uid']])->getBody();

        self::assertTrue(str_contains($html, 'action=invoice'), 'show links the invoice');
        self::assertTrue(str_contains($html, 'value="resendConfirmation"'), 'show has resend button');
    }

    #[Test]
    public function invoiceActionsRenderInvoicePdfAndXrechnung(): void
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1]);
        $pid = (int)$order['pid'];
        $uid = (int)$order['uid'];

        $inv = $this->call(['id' => $pid, 'action' => 'invoice', 'order' => $uid]);
        $body = (string)$inv->getBody();
        self::assertSame(200, $inv->getStatusCode(), 'invoice action returns 200');
        self::assertTrue(str_contains($body, $order['order_number']), 'invoice contains order number');
        self::assertTrue(str_contains($body, '<title>'), 'invoice is a full HTML document');

        $pdf = $this->call(['id' => $pid, 'action' => 'invoicePdf', 'order' => $uid]);
        self::assertSame('application/pdf', $pdf->getHeaderLine('Content-Type'), 'invoicePdf returns application/pdf');
        self::assertTrue(str_starts_with((string)$pdf->getBody(), '%PDF-'), 'invoicePdf body is a PDF');

        $xrechnung = $this->call(['id' => $pid, 'action' => 'xrechnung', 'order' => $uid]);
        self::assertTrue(str_contains((string)$xrechnung->getBody(), 'xrechnung_3.0'), 'xrechnung contains XRechnung 3.0 marker');
    }

    #[Test]
    public function resendConfirmationSendsMailOnlyOnPostFromCorrectFolder(): void
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1]);
        $pid = (int)$order['pid'];
        $uid = (int)$order['uid'];

        $before = count($this->mailSubjects());

        $response = $this->call(['id' => $pid, 'action' => 'resendConfirmation', 'order' => $uid], 'POST');
        self::assertTrue(in_array($response->getStatusCode(), [302, 303], true), 'resend: redirect back');

        $after = count($this->mailSubjects());
        self::assertSame($before + 1, $after, 'resend: one mail sent');

        $this->call(['id' => $pid, 'action' => 'resendConfirmation', 'order' => $uid], 'GET');
        self::assertSame($after, count($this->mailSubjects()), 'resend via GET sends nothing');

        $this->call(['id' => 1, 'action' => 'resendConfirmation', 'order' => $uid], 'POST');
        self::assertSame($after, count($this->mailSubjects()), 'resend from another folder sends nothing');
    }
}