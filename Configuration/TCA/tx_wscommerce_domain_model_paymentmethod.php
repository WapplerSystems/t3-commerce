<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:paymentmethod';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        'label_alt' => 'provider',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'rootLevel' => -1,
        'languageField' => 'sys_language_uid',
        'transOrigPointerField' => 'l10n_parent',
        'transOrigDiffSourceField' => 'l10n_diffsource',
        'enablecolumns' => ['disabled' => 'hidden'],
        'typeicon_classes' => ['default' => 'actions-credit-card'],
    ],
    'columns' => [
        'title' => [
            'label' => $ll . '.title',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true],
        ],
        'description' => [
            'label' => $ll . '.description',
            'description' => $ll . '.description.description',
            'config' => ['type' => 'text', 'rows' => 4, 'enableRichtext' => true],
        ],
        'provider' => [
            'label' => $ll . '.provider',
            'description' => $ll . '.provider.description',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                // Built-in providers. Provider packages (Payrexx, Stripe, PayPal) will add their items
                // through the provider registry (DI tag ws_commerce.payment_provider) via itemsProcFunc.
                'items' => [
                    ['label' => $ll . '.provider.invoice', 'value' => 'invoice'],
                    ['label' => $ll . '.provider.prepayment', 'value' => 'prepayment'],
                    ['label' => $ll . '.provider.cash', 'value' => 'cash'],
                ],
                'default' => 'invoice',
            ],
        ],
        'fee' => [
            'label' => $ll . '.fee',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal'],
        ],
        'fee_type' => [
            'label' => $ll . '.fee_type',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => $ll . '.fee_type.fixed', 'value' => 'fixed'],
                    ['label' => $ll . '.fee_type.percent', 'value' => 'percent'],
                ],
                'default' => 'fixed',
            ],
        ],
        'min_order_total' => [
            'label' => $ll . '.min_order_total',
            'description' => $ll . '.empty_no_limit',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'nullable' => true, 'default' => null],
        ],
        'max_order_total' => [
            'label' => $ll . '.max_order_total',
            'description' => $ll . '.empty_no_limit',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'nullable' => true, 'default' => null],
        ],
        'currencies' => [
            'label' => $ll . '.currencies',
            'description' => $ll . '.currencies.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'input', 'size' => 20, 'max' => 64, 'placeholder' => 'CHF,EUR', 'eval' => 'trim,upper'],
        ],
        'countries' => [
            'label' => $ll . '.countries',
            'description' => $ll . '.empty_all',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectMultipleSideBySide',
                'itemsProcFunc' => \WapplerSystems\Commerce\Tca\CountryItems::class . '->addItems',
                // labels are LLL keys at itemsProcFunc time; sortItems sorts after translation
                'sortItems' => ['label' => 'asc'],
                'size' => 8,
                'enableMultiSelectFilterTextfield' => true,
            ],
        ],
        'customer_groups' => [
            'label' => $ll . '.customer_groups',
            'description' => $ll . '.empty_all',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectMultipleSideBySide',
                'foreign_table' => 'fe_groups',
                'size' => 5,
            ],
        ],
    ],
    'types' => [
        '0' => ['showitem' => '--div--;core.form.tabs:general, title, provider, description, --palette--;;fee, --div--;' . $ll . '.tab.conditions, --palette--;;total, currencies, countries, customer_groups, --div--;core.form.tabs:access, hidden, --div--;core.form.tabs:language, sys_language_uid, l10n_parent'],
    ],
    'palettes' => [
        'fee' => ['showitem' => 'fee, fee_type'],
        'total' => ['showitem' => 'min_order_total, max_order_total'],
    ],
];
