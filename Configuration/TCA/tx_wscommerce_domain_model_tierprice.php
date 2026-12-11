<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:tierprice';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'min_qty',
        'label_alt' => 'value',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'default_sortby' => 'site, customer_group, min_qty',
        'hideTable' => true,
        'typeicon_classes' => ['default' => 'actions-credit-card'],
    ],
    'columns' => [
        'product' => ['config' => ['type' => 'passthrough']],
        'customer_group' => [
            'label' => $ll . '.customer_group',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'foreign_table' => 'fe_groups',
                'items' => [['label' => $ll . '.customer_group.all', 'value' => 0]],
                'default' => 0,
            ],
        ],
        'site' => [
            'label' => $ll . '.site',
            'description' => $ll . '.site.description',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [['label' => $ll . '.site.all', 'value' => '']],
                'itemsProcFunc' => \WapplerSystems\Commerce\Tca\SiteItems::class . '->addItems',
                'default' => '',
            ],
        ],
        'min_qty' => ['label' => $ll . '.min_qty', 'config' => ['type' => 'number', 'format' => 'decimal', 'default' => 1]],
        'value' => ['label' => $ll . '.value', 'config' => ['type' => 'number', 'format' => 'decimal']],
        'value_type' => [
            'label' => $ll . '.value_type',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => $ll . '.value_type.fixed', 'value' => 'fixed'],
                    ['label' => $ll . '.value_type.discount', 'value' => 'discount'],
                ],
                'default' => 'fixed',
            ],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'site, customer_group, min_qty, value, value_type'],
    ],
];
