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
        $view->assignMultiple([
            'id' => $id,
            'period' => $period,
            'periods' => self::PERIODS,
            'from' => date('Y-m-d', $from),
            // the form shows the last day included
            'to' => date('Y-m-d', $to - 86400),
            'byMonth' => $byMonth,
            'summary' => $this->report->summary($id, $from, $to, $byMonth),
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
