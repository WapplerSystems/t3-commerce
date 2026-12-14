<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:taxrate';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        'label_alt' => 'rate',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'default_sortby' => 'country, tax_class',
        'typeicon_classes' => ['default' => 'actions-calculator'],
    ],
    'columns' => [
        'title' => [
            'label' => $ll . '.title',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true, 'placeholder' => 'CH Normalsatz'],
        ],
        'tax_class' => [
            'label' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:product.tax_class',
            'config' => ['type' => 'select', 'renderType' => 'selectSingle', 'items' => \WapplerSystems\Commerce\Tax\TaxClass::tcaItems(), 'default' => 'standard'],
        ],
        'country' => [
            'label' => $ll . '.country',
            'description' => $ll . '.country.description',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [['label' => $ll . '.country.all', 'value' => '']],
                'itemsProcFunc' => \WapplerSystems\Commerce\Tca\CountryItems::class . '->addItems',
                'sortItems' => ['label' => 'asc'],
            ],
        ],
        'region' => [
            'label' => $ll . '.region',
            'description' => $ll . '.region.description',
            'config' => ['type' => 'input', 'size' => 20, 'max' => 100, 'eval' => 'trim', 'placeholder' => 'MI'],
        ],
        'rate' => [
            'label' => $ll . '.rate',
            'config' => ['type' => 'number', 'format' => 'decimal', 'range' => ['lower' => 0, 'upper' => 100]],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'title, tax_class, country, region, rate'],
    ],
];
