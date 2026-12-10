<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Dashboard;

use TYPO3\CMS\Backend\View\BackendViewFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Dashboard\Widgets\WidgetConfigurationInterface;
use TYPO3\CMS\Dashboard\Widgets\WidgetContext;
use TYPO3\CMS\Dashboard\Widgets\WidgetRendererInterface;
use TYPO3\CMS\Dashboard\Widgets\WidgetResult;
use WapplerSystems\Commerce\Order\OpenOrdersQuery;

/**
 * Dashboard widget "Open orders": counts (new, to ship, prepayment open) and the newest open orders with a link into
 * the order module. Registered in Configuration/Services.php only when EXT:dashboard is installed.
 */
final readonly class OpenOrdersWidget implements WidgetRendererInterface
{
    public function __construct(
        private WidgetConfigurationInterface $configuration,
        private OpenOrdersQuery $query,
        private BackendViewFactory $backendViewFactory,
        private array $options = [],
    ) {}

    public function getSettingsDefinitions(): array
    {
        return [];
    }

    public function renderWidget(WidgetContext $context): WidgetResult
    {
        $user = $GLOBALS['BE_USER'];
        $folders = $user instanceof BackendUserAuthentication ? $this->query->readableFolders($user) : [];
        $locale = (string)($GLOBALS['LANG']?->getLocale() ?? 'en');
        $view = $this->backendViewFactory->create($context->request, ['typo3/cms-dashboard', 'wapplersystems/commerce']);
        $view->assignMultiple([
            'configuration' => $this->configuration,
            'counts' => $this->query->counts($folders),
            'orders' => $this->query->latestOpen($folders, (int)($this->options['limit'] ?? 8)),
            'folder' => $folders[0] ?? 0,
            'locale' => $locale === 'default' ? 'en' : $locale,
        ]);
        return new WidgetResult(content: $view->render('Widget/OpenOrders'), refreshable: true);
    }
}
