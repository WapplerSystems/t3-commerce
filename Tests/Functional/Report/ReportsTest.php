<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Report;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\Module\ModuleRegistry;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use WapplerSystems\Commerce\Controller\Backend\ReportModuleController;
use WapplerSystems\Commerce\Order\OrderCsvExporter;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Reports: low stock and abandoned cart widgets, period comparison and currency deltas, CSV export sanitization.
 * The report page uses a backend module request and the demo catalog with cart reminder enabled.
 */
final class ReportsTest extends CommerceTestCase
{
    protected function siteSettings(): array
    {
        return ['cartReminder' => ['enabled' => true, 'delayHours' => 4]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
    }

    #[Test]
    public function reportPageShowsLowStockAndAbandonedCarts(): void
    {
        $folder = self::$demo['folder'];
        $productUid = $this->productUid('DEMO-MUEHLE-01');

        $before = $this->countAbandonedCarts($this->callReport(['id' => $folder, 'period' => 'this_month']));

        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product');
        $connection->update('tx_wscommerce_domain_model_product', ['stock' => 1], ['uid' => $productUid]);

        $t = time() - 7200;
        $cartConnection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_cart');
        $cartConnection->insert('tx_wscommerce_cart', [
            'crdate' => $t,
            'tstamp' => $t,
            'token_hash' => hash('sha256', 'reporttest' . $t),
            'site' => 'main',
            'reminder_consent_at' => $t,
        ]);
        $cartUid = (int)$cartConnection->lastInsertId();

        $itemConnection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_cart_item');
        $itemConnection->insert('tx_wscommerce_cart_item', [
            'crdate' => $t,
            'tstamp' => $t,
            'cart' => $cartUid,
            'product' => $productUid,
            'quantity' => 3,
            'options_hash' => '',
            'title' => 'x',
        ]);

        $html = $this->callReport(['id' => $folder, 'period' => 'this_month']);
        $lowStockText = $this->textBeforeAbandoned($html);
        self::assertSame(true, str_contains($html, 'id="wsc-report-lowstock"'), 'low stock section lists the grinder with stock 1');
        self::assertSame(1, preg_match('/DEMO-MUEHLE-01\s*1\s/', $lowStockText), 'low stock section lists the grinder with stock 1');

        $abandonedCount = $this->countAbandonedCarts($html);
        self::assertSame($before + 1, $abandonedCount, 'abandoned carts: fixture cart counted (' . $before . ' → ' . $abandonedCount . ')');

        $thresholdHtml = $this->callReport(['id' => $folder, 'period' => 'this_month', 'threshold' => '0']);
        $thresholdText = $this->textBeforeAbandoned($thresholdHtml);
        self::assertSame(false, str_contains($thresholdText, 'DEMO-MUEHLE-01 1 '), 'threshold 0: grinder (1) no longer listed');
        self::assertSame(0, preg_match('/DEMO-MUEHLE-01\s*1\s/', $thresholdText), 'threshold 0: grinder (1) no longer listed');
    }

    #[Test]
    public function previousPeriodRanges(): void
    {
        $t = static fn(string $d): int => (new \DateTimeImmutable($d))->getTimestamp();
        $range = static fn(array $r): string => date('Y-m-d', $r[0]) . '/' . date('Y-m-d', $r[1]);
        $controller = ReportModuleController::class;

        self::assertSame('2026-11-01/2026-11-15', $range($controller::previous('this_month', $t('2026-12-01'), $t('2027-01-01'), $t('2026-12-14 15:00'))), 'this month on the 14th → 1st–14th of last month');
        self::assertSame('2026-02-01/2026-03-01', $range($controller::previous('this_month', $t('2026-03-01'), $t('2026-04-01'), $t('2026-03-31 10:00'))), 'this month on 31 March → all of February (clipped)');
        self::assertSame('2025-01-01/2025-12-15', $range($controller::previous('this_year', $t('2026-01-01'), $t('2027-01-01'), $t('2026-12-14'))), 'this year → same days last year');
        self::assertSame('2026-10-01/2026-11-01', $range($controller::previous('last_month', $t('2026-11-01'), $t('2026-12-01'), $t('2026-12-14'))), 'last month → the month before');

        $last30 = $controller::previous('last_30', $t('2026-11-15'), $t('2026-12-15'), $t('2026-12-14'));
        self::assertSame('2026-10-16/2026-11-15', $range($last30), '30 days across the DST change → 30 whole days before');
        $last30Midnight = $controller::previous('last_30', $t('2026-11-15'), $t('2026-12-15'), 0);
        self::assertSame('00:00', date('H:i', $last30Midnight[0]), '30 days across the DST change → 30 whole days before');
    }

    #[Test]
    public function currencyComparison(): void
    {
        $comparison = ReportModuleController::compare(
            [
                'CHF' => ['revenue' => '110.00', 'orders' => 2, 'average' => '55.00'],
                'EUR' => ['revenue' => '10.00', 'orders' => 1, 'average' => '10.00'],
            ],
            [
                'CHF' => ['revenue' => '100.00', 'orders' => 4, 'average' => '25.00'],
            ]
        );

        self::assertSame(
            [
                'CHF' => ['revenue' => '10.0', 'orders' => '-50.0', 'average' => '120.0'],
                'EUR' => ['revenue' => null, 'orders' => null, 'average' => null],
            ],
            $comparison,
            'compare: +10 % revenue, −50 % orders, +120 % average; currency without previous → null'
        );
    }

    #[Test]
    public function csvTableSanitizesFormulasAndKeepsAmounts(): void
    {
        $csv = (new OrderCsvExporter())->table([['title', 'amount'], ['=HYPERLINK("x")', '-5.00']]);

        self::assertSame(true, str_starts_with($csv, "\xEF\xBB\xBF"), 'CSV table: BOM, semicolon, formula neutralized, negative amount kept');
        self::assertSame(true, str_contains($csv, "\"'=HYPERLINK(\"\"x\"\")\";-5.00"), 'CSV table: BOM, semicolon, formula neutralized, negative amount kept');
    }

    private function callReport(array $params): string
    {
        $module = $this->get(ModuleRegistry::class)->getModule('commerce_reports');
        $route = $this->get(Router::class)->getRoute('commerce_reports');
        $request = (new ServerRequest('https://example.com/typo3/module/commerce/reports', 'POST'))
            ->withQueryParams(['id' => $params['id']])
            ->withParsedBody($params)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('module', $module)
            ->withAttribute('route', $route)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams([
                'HTTPS' => 'on',
                'HTTP_HOST' => 'example.com',
                'SCRIPT_NAME' => '/typo3/index.php',
            ]));
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $controller = $this->get(ReportModuleController::class);
        return (string)$controller->handleRequest($request)->getBody();
    }

    private function countAbandonedCarts(string $html): int
    {
        $text = preg_replace('/\s+/', ' ', strip_tags($html));
        if (!is_string($text) || !preg_match('/Carts not ordered\s*(\d+)/', $text, $m)) {
            return -1;
        }
        return (int)$m[1];
    }

    private function textBeforeAbandoned(string $html): string
    {
        $text = preg_replace('/\s+/', ' ', strip_tags(explode('id="wsc-report-abandoned"', $html)[0]));
        return (string)$text;
    }
}