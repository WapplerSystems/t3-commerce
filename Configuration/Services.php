<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use TYPO3\CMS\Backend\View\BackendViewFactory;
use TYPO3\CMS\Dashboard\WidgetRegistry;
use WapplerSystems\Commerce\Dashboard\OpenOrdersWidget;
use WapplerSystems\Commerce\Order\OpenOrdersQuery;

return static function (ContainerConfigurator $configurator, ContainerBuilder $containerBuilder): void {
    // dashboard widgets only when EXT:dashboard is installed (a Services.yaml entry would break without it)
    if (!$containerBuilder->hasDefinition(WidgetRegistry::class)) {
        return;
    }
    $configurator->services()->set('dashboard.widget.wscommerce_open_orders')
        ->class(OpenOrdersWidget::class)
        ->arg('$query', new Reference(OpenOrdersQuery::class))
        ->arg('$backendViewFactory', new Reference(BackendViewFactory::class))
        ->arg('$options', ['limit' => 8])
        ->tag('dashboard.widget', [
            'identifier' => 'wscommerceOpenOrders',
            'groupNames' => 'general',
            'title' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:widget.openOrders.title',
            'description' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:widget.openOrders.description',
            'iconIdentifier' => 'module-commerce-orders',
            'height' => 'medium',
            'width' => 'medium',
        ]);
};
