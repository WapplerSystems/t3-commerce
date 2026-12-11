<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:stockitem';

// Quantity of a product in one stock (inline child of the product).
return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'stock',
        'label_alt' => 'qty',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'default_sortby' => 'stock',
        'hideTable' => true,
        'typeicon_classes' => ['default' => 'actions-database'],
    ],
    'columns' => [
        'product' => ['config' => ['type' => 'passthrough']],
        'stock' => [
            'label' => $ll . '.stock',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'foreign_table' => 'tx_wscommerce_domain_model_stock',
                'required' => true,
                'minitems' => 1,
            ],
        ],
        'qty' => ['label' => $ll . '.qty', 'config' => ['type' => 'number']],
    ],
    'types' => [
        '0' => ['showitem' => 'stock, qty'],
    ],
];
