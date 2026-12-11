<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:siteprice';

// Price of a product in one store (site) – Magento's price scope "website": replaces the base and the special
// price there, in the currency of that site (commerce.currency). Inline child of the product, one per site.
return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'site',
        'label_alt' => 'price',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'default_sortby' => 'site',
        'hideTable' => true,
        'typeicon_classes' => ['default' => 'actions-currency-euro'],
    ],
    'columns' => [
        'product' => ['config' => ['type' => 'passthrough']],
        'site' => [
            'label' => $ll . '.site',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'itemsProcFunc' => \WapplerSystems\Commerce\Tca\SiteItems::class . '->addItems',
                'required' => true,
            ],
        ],
        'price' => ['label' => $ll . '.price', 'config' => ['type' => 'number', 'format' => 'decimal', 'required' => true]],
        'special_price' => [
            'label' => $ll . '.special_price',
            'description' => $ll . '.special_price.description',
            'config' => ['type' => 'number', 'format' => 'decimal', 'nullable' => true, 'default' => null],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'site, --palette--;;prices'],
    ],
    'palettes' => [
        'prices' => ['showitem' => 'price, special_price'],
    ],
];
