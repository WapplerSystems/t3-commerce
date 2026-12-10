<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:shippingmethod';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'languageField' => 'sys_language_uid',
        'transOrigPointerField' => 'l10n_parent',
        'transOrigDiffSourceField' => 'l10n_diffsource',
        'enablecolumns' => ['disabled' => 'hidden'],
        'typeicon_classes' => ['default' => 'actions-truck'],
    ],
    'columns' => [
        'title' => [
            'label' => $ll . '.title',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true],
        ],
        'description' => [
            'label' => $ll . '.description',
            'config' => ['type' => 'text', 'rows' => 3],
        ],
        'pickup' => [
            'label' => $ll . '.pickup',
            'description' => $ll . '.pickup.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
        ],
        'price' => [
            'label' => $ll . '.price',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal'],
        ],
        'weight_rates' => [
            'label' => $ll . '.weight_rates',
            'description' => $ll . '.weight_rates.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'text', 'rows' => 5, 'cols' => 20, 'placeholder' => "2 = 9.00\n10 = 14.50\n30 = 24.00"],
        ],
        'free_from' => [
            'label' => $ll . '.free_from',
            'description' => $ll . '.free_from.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'nullable' => true, 'default' => null],
        ],
        'tax_class' => [
            'label' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:product.tax_class',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'select', 'renderType' => 'selectSingle', 'items' => \WapplerSystems\Commerce\Tax\TaxClass::tcaItems(), 'default' => 'standard'],
        ],
        'countries' => [
            'label' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:paymentmethod.countries',
            'description' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:paymentmethod.empty_all',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectMultipleSideBySide',
                'itemsProcFunc' => \WapplerSystems\Commerce\Tca\CountryItems::class . '->addItems',
                'sortItems' => ['label' => 'asc'],
                'size' => 8,
            ],
        ],
    ],
    'types' => [
        '0' => ['showitem' => '--div--;core.form.tabs:general, title, description, pickup, --palette--;;price, weight_rates, tax_class, countries, --div--;core.form.tabs:access, hidden, --div--;core.form.tabs:language, sys_language_uid, l10n_parent'],
    ],
    'palettes' => [
        'price' => ['showitem' => 'price, free_from'],
    ],
];
