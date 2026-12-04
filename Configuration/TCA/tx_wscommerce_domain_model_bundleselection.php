<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:bundleselection';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'selection_product',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'hideTable' => true,
        'typeicon_classes' => ['default' => 'actions-check-square'],
    ],
    'columns' => [
        'bundle_option' => ['config' => ['type' => 'passthrough']],
        'selection_product' => [
            'label' => $ll . '.selection_product',
            'config' => [
                'type' => 'group',
                'allowed' => 'tx_wscommerce_domain_model_product',
                'size' => 1,
                'maxitems' => 1,
                'minitems' => 1,
                'relationship' => 'manyToOne',
            ],
        ],
        'default_qty' => ['label' => $ll . '.default_qty', 'config' => ['type' => 'number', 'format' => 'decimal', 'default' => 1]],
        'can_change_qty' => ['label' => $ll . '.can_change_qty', 'config' => ['type' => 'check', 'renderType' => 'checkboxToggle']],
        'is_default' => ['label' => $ll . '.is_default', 'config' => ['type' => 'check', 'renderType' => 'checkboxToggle']],
        'price' => [
            'label' => $ll . '.price',
            'description' => $ll . '.price.description',
            'config' => ['type' => 'number', 'format' => 'decimal'],
        ],
        'price_type' => [
            'label' => $ll . '.price_type',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => $ll . '.price_type.fixed', 'value' => 'fixed'],
                    ['label' => $ll . '.price_type.percent', 'value' => 'percent'],
                ],
                'default' => 'fixed',
            ],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'selection_product, --palette--;;qty, --palette--;;price'],
    ],
    'palettes' => [
        'qty' => ['showitem' => 'default_qty, can_change_qty, is_default'],
        'price' => ['showitem' => 'price, price_type'],
    ],
];
