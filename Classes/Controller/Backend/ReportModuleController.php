<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller\Backend;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Report\SalesReport;

/**
 * Backend module "Shop > Reports": sales of the order folder chosen in the page tree for a period – orders, revenue,
 * average, discounts, shipping, tax per rate, by day or month, payment methods, status, best sellers.
 * Reading needs show access to the folder and select access to the order table.
 */
#[AsController]
final class ReportModuleController
{
    private const LL = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:';
    public const PERIODS = ['this_month', 'last_month', 'last_30', 'this_year', 'last_year', 'custom'];

    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly SalesReport $report,
        private readonly UriBuilder $uriBuilder,
        private readonly \WapplerSystems\Commerce\Report\InventoryReport $inventory,
        private readonly \TYPO3\CMS\Core\Site\SiteFinder $siteFinder,
        private readonly \WapplerSystems\Commerce\Order\OrderCsvExporter $csv,
    ) {}

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $params = array_merge($request->getQueryParams(), (array)($request->getParsedBody() ?? []));
        $id = (int)($params['id'] ?? 0);
        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle($GLOBALS['LANG']->sL(self::LL . 'mlang_reports.title'));
        $locale = (string)($GLOBALS['LANG']->getLocale() ?? 'en');
        $view->assign('locale', $locale === 'default' ? 'en' : $locale);
        $page = $id > 0 ? BackendUtility::readPageAccess($id, $this->user()->getPagePermsClause(Permission::PAGE_SHOW)) : false;
        if ($page !== false && $page !== []) {
            $view->getDocHeaderComponent()->setPageBreadcrumb($page);
        }
        if ($page === false || $page === [] || !$this->user()->check('tables_select', OrderRepository::TABLE)) {
            $view->assign('noAccess', $id > 0);
            return $view->renderResponse('Backend/Report/Index');
        }

        [$period, $from, $to] = $this->period($params);
        $byMonth = $to - $from > 62 * 86400;
        $summary = $this->report->summary($id, $from, $to, $byMonth);
        $export = (string)($params['export'] ?? '');
        if ($export !== '' && $request->getMethod() === 'POST') {
            return $this->csvResponse($export, $id, $from, $to, $summary);
        }
        [$previousFrom, $previousTo] = self::previous($period, $from, $to, time());
        $previous = $this->report->summary($id, $previousFrom, $previousTo, false);
        $view->assignMultiple([
            'previous' => [
                'from' => date('Y-m-d', $previousFrom),
                'to' => date('Y-m-d', $previousTo - 86400),
                'currencies' => $previous['currencies'],
                'compare' => self::compare($summary['currencies'], $previous['currencies']),
            ],
            'id' => $id,
            'period' => $period,
            'periods' => self::PERIODS,
            'from' => date('Y-m-d', $from),
            // the form shows the last day included
            'to' => date('Y-m-d', $to - 86400),
            'byMonth' => $byMonth,
            'summary' => $summary,
            'bestsellers' => $this->report->bestsellers($id, $from, $to),
        ]);
        // stock and carts belong to the store of the folder
        try {
            $site = $this->siteFinder->getSiteByPageId($id);
        } catch (\TYPO3\CMS\Core\Exception\SiteNotFoundException) {
            $site = null;
        }
        if ($site !== null) {
            $settings = \WapplerSystems\Commerce\Checkout\CheckoutSettings::fromSite($site);
            $threshold = isset($params['threshold']) && is_numeric($params['threshold']) ? max(0, (int)$params['threshold']) : max(5, $settings->lowStockThreshold);
            $view->assignMultiple([
                'threshold' => $threshold,
                'lowStock' => $this->inventory->lowStock($settings->storagePids, $site->getIdentifier(), $id, $threshold, time()),
                'abandoned' => $this->inventory->abandonedCarts($site->getIdentifier(), $from, $to, time()),
                'listPricesIncludeTax' => $settings->pricesIncludeTax,
                'storeCurrency' => $settings->currency,
            ]);
        }
        $view->assignMultiple([
            'formUrl' => (string)$this->uriBuilder->buildUriFromRoute('commerce_reports', ['id' => $id]),
        ]);
        return $view->renderResponse('Backend/Report/Show');
    }

    /**
     * The period to compare with. Running periods (this month, this year) are compared with the same elapsed span of
     * the previous month/year – 1–14 December with 1–14 November, not with all of November. Closed periods with the
     * one before: last month with the month before, last year with the year before, 30 days and custom ranges with
     * the same number of days right before.
     *
     * @return array{0: int, 1: int} from (inclusive), to (exclusive)
     */
    public static function previous(string $period, int $from, int $to, int $now): array
    {
        $start = (new \DateTimeImmutable())->setTimestamp($from);
        // running periods: whole days elapsed so far, today included (in days, so a DST change does not shift it)
        $elapsed = static function (\DateTimeImmutable $previousStart, \DateTimeImmutable $previousEnd) use ($start, $from, $to, $now): array {
            $today = (new \DateTimeImmutable())->setTimestamp(max($now, $from))->setTime(0, 0);
            $days = min((int)$start->diff($today)->days + 1, (int)$start->diff((new \DateTimeImmutable())->setTimestamp($to))->days);
            $end = $previousStart->modify('+' . $days . ' days');
            return [$previousStart->getTimestamp(), min($end, $previousEnd)->getTimestamp()];
        };
        return match ($period) {
            'this_month' => $elapsed($start->modify('first day of last month'), $start),
            'this_year' => $elapsed($start->modify('-1 year'), $start),
            'last_month' => [$start->modify('first day of last month')->getTimestamp(), $from],
            'last_year' => [$start->modify('-1 year')->getTimestamp(), $from],
            default => [$start->modify('-' . (int)$start->diff((new \DateTimeImmutable())->setTimestamp($to))->days . ' days')->getTimestamp(), $from],
        };
    }

    /**
     * Change against the previous period per currency, in percent (null when the previous value is 0).
     *
     * @return array<string, array{revenue: ?string, orders: ?string, average: ?string}>
     */
    public static function compare(array $current, array $previous): array
    {
        $percent = static fn(string $now, string $before): ?string => bccomp($before, '0', 2) === 0 ? null
            : bcdiv(bcmul(bcsub($now, $before, 4), '100', 4), $before, 1);
        $result = [];
        foreach ($current as $currency => $c) {
            $p = $previous[$currency] ?? null;
            $result[$currency] = [
                'revenue' => $p === null ? null : $percent($c['revenue'], $p['revenue']),
                'orders' => $p === null ? null : $percent((string)$c['orders'], (string)$p['orders']),
                'average' => $p === null ? null : $percent($c['average'], $p['average']),
            ];
        }
        return $result;
    }

    /** Report tables as CSV (same format as the order export: UTF-8 with BOM, semicolon, amounts with a dot). */
    private function csvResponse(string $export, int $folder, int $from, int $to, array $summary): ResponseInterface
    {
        $currencies = array_keys($summary['currencies']);
        $bestsellers = $export === 'bestsellers' ? $this->report->bestsellers($folder, $from, $to, 1000) : [];
        $lines = match ($export) {
            'bestsellers' => [
                ['rank', 'sku', 'title', 'pieces', 'orders', 'net_revenue', 'currency'],
                ...array_map(static fn(array $row, int $i) => [$i + 1, $row['sku'], $row['title'], $row['quantity'], $row['orders'], $row['revenue'], $row['currency']],
                    $bestsellers, array_keys($bestsellers)),
            ],
            'payment' => [
                ['payment_method', 'orders', ...array_map(static fn(string $c) => 'revenue_' . $c, $currencies)],
                ...array_map(static fn(array $row) => [$row['title'], $row['orders'], ...array_map(static fn(string $c) => $row['revenue'][$c] ?? '0.00', $currencies)], $summary['payment']),
            ],
            default => [
                ['period', 'orders', ...array_map(static fn(string $c) => 'revenue_' . $c, $currencies)],
                ...array_map(static fn(array $row) => [$row['label'], $row['orders'], ...array_map(static fn(string $c) => $row['revenue'][$c] ?? '0.00', $currencies)], $summary['periods']),
            ],
        };
        $name = sprintf('report-%s-%d-%s-%s.csv', in_array($export, ['bestsellers', 'payment'], true) ? $export : 'periods', $folder, date('Ymd', $from), date('Ymd', $to - 86400));
        return (new \TYPO3\CMS\Core\Http\Response())
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->withHeader('Cache-Control', 'no-store, private')
            ->withBody((new \TYPO3\CMS\Core\Http\StreamFactory())->createStream($this->csv->table($lines)));
    }

    /** @return array{0: string, 1: int, 2: int} period key, from (inclusive), to (exclusive) – midnight, server time */
    private function period(array $params): array
    {
        $period = in_array($params['period'] ?? '', self::PERIODS, true) ? (string)$params['period'] : 'this_month';
        $today = new \DateTimeImmutable('today');
        [$from, $to] = match ($period) {
            'last_month' => [$today->modify('first day of last month'), $today->modify('first day of this month')],
            'last_30' => [$today->modify('-29 days'), $today->modify('+1 day')],
            'this_year' => [$today->setDate((int)$today->format('Y'), 1, 1), $today->setDate((int)$today->format('Y') + 1, 1, 1)],
            'last_year' => [$today->setDate((int)$today->format('Y') - 1, 1, 1), $today->setDate((int)$today->format('Y'), 1, 1)],
            'custom' => $this->custom($params, $today),
            default => [$today->modify('first day of this month'), $today->modify('first day of next month')],
        };
        return [$period, $from->getTimestamp(), $to->getTimestamp()];
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} */
    private function custom(array $params, \DateTimeImmutable $today): array
    {
        $parse = static fn(string $value): ?\DateTimeImmutable => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
            ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $value) ?: null)
            : null;
        $from = $parse((string)($params['from'] ?? '')) ?? $today->modify('first day of this month');
        $to = ($parse((string)($params['to'] ?? '')) ?? $today)->modify('+1 day');
        if ($to <= $from) {
            $to = $from->modify('+1 day');
        }
        // at most ten years in one report
        if ($from->diff($to)->y >= 10) {
            $from = $to->modify('-10 years');
        }
        return [$from, $to];
    }

    private function user(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}
