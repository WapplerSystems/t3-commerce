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
        'value_rates' => [
            'label' => $ll . '.value_rates',
            'description' => $ll . '.value_rates.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'text', 'rows' => 4, 'cols' => 20, 'placeholder' => "0 = 15.00\n50 = 10.00\n100 = 5.00"],
        ],
        'volume_rates' => [
            'label' => $ll . '.volume_rates',
            'description' => $ll . '.volume_rates.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'text', 'rows' => 5, 'cols' => 20, 'placeholder' => "0.5 = 89.00\n1.2 = 129.00\n2.4 = 189.00"],
        ],
        'volumetric_divisor' => [
            'label' => $ll . '.volumetric_divisor',
            'description' => $ll . '.volumetric_divisor.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'range' => ['lower' => 0]],
        ],
        'max_weight' => [
            'label' => $ll . '.max_weight',
            'description' => $ll . '.limit.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'range' => ['lower' => 0]],
        ],
        'max_piece_weight' => [
            'label' => $ll . '.max_piece_weight',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'range' => ['lower' => 0]],
        ],
        'max_length' => [
            'label' => $ll . '.max_length',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'range' => ['lower' => 0]],
        ],
        'max_girth' => [
            'label' => $ll . '.max_girth',
            'description' => $ll . '.max_girth.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'range' => ['lower' => 0]],
        ],
        'max_volume' => [
            'label' => $ll . '.max_volume',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'range' => ['lower' => 0]],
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
        'regions' => [
            'label' => $ll . '.regions',
            'description' => $ll . '.regions.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'input', 'size' => 30, 'max' => 255, 'eval' => 'trim', 'placeholder' => '!AK, !HI'],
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
        '0' => ['showitem' => '--div--;core.form.tabs:general, title, description, pickup, --palette--;;price, value_rates, weight_rates, tax_class, countries, regions, --div--;' . $ll . '.tab.limits, --palette--;;limits, --palette--;;volume, --div--;core.form.tabs:access, hidden, --div--;core.form.tabs:language, sys_language_uid, l10n_parent'],
    ],
    'palettes' => [
        'price' => ['showitem' => 'price, free_from'],
        'limits' => ['label' => $ll . '.limits', 'showitem' => 'max_weight, max_piece_weight, --linebreak--, max_length, max_girth, max_volume'],
        'volume' => ['label' => $ll . '.volume', 'showitem' => 'volumetric_divisor, --linebreak--, volume_rates'],
    ],
];
