<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:customoptionvalue';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'hideTable' => true,
        'languageField' => 'sys_language_uid',
        'transOrigPointerField' => 'l10n_parent',
        'transOrigDiffSourceField' => 'l10n_diffsource',
        'typeicon_classes' => ['default' => 'actions-circle'],
    ],
    'columns' => [
        'custom_option' => ['config' => ['type' => 'passthrough']],
        'title' => [
            'label' => $ll . '.title',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true],
        ],
        'price' => ['label' => $ll . '.price', 'l10n_mode' => 'exclude', 'config' => ['type' => 'number', 'format' => 'decimal']],
        'price_type' => [
            'label' => $ll . '.price_type',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:customoption.price_type.fixed', 'value' => 'fixed'],
                    ['label' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:customoption.price_type.percent', 'value' => 'percent'],
                ],
                'default' => 'fixed',
            ],
        ],
        'sku_suffix' => ['label' => $ll . '.sku_suffix', 'l10n_mode' => 'exclude', 'config' => ['type' => 'input', 'size' => 20, 'max' => 64]],
    ],
    'types' => [
        '0' => ['showitem' => 'title, --palette--;;price'],
    ],
    'palettes' => [
        'price' => ['showitem' => 'price, price_type, sku_suffix'],
    ],
];
