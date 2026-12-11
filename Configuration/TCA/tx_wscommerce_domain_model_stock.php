<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:stock';

// A stock (warehouse) serving one or more stores (sites) – simplified Magento MSI, see StockRepository.
return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'enablecolumns' => ['disabled' => 'hidden'],
        'typeicon_classes' => ['default' => 'actions-database'],
        'searchFields' => 'title',
    ],
    'columns' => [
        'title' => [
            'label' => $ll . '.title',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true],
        ],
        'sites' => [
            'label' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:sites',
            'description' => $ll . '.sites.description',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectCheckBox',
                'itemsProcFunc' => \WapplerSystems\Commerce\Tca\SiteItems::class . '->addItems',
            ],
        ],
        'hidden' => [
            'label' => 'core.db.general:disable',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
        ],
    ],
    'types' => [
        '0' => ['showitem' => '--div--;core.form.tabs:general, title, sites, --div--;core.form.tabs:access, hidden'],
    ],
];
