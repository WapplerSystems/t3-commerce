<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:customoption';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'hideTable' => true,
        'type' => 'input_type',
        'languageField' => 'sys_language_uid',
        'transOrigPointerField' => 'l10n_parent',
        'transOrigDiffSourceField' => 'l10n_diffsource',
        'typeicon_classes' => ['default' => 'actions-document-edit'],
    ],
    'columns' => [
        'product' => ['config' => ['type' => 'passthrough']],
        'title' => [
            'label' => $ll . '.title',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true],
        ],
        'input_type' => [
            'label' => $ll . '.input_type',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => $ll . '.input_type.field', 'value' => 'field'],
                    ['label' => $ll . '.input_type.area', 'value' => 'area'],
                    ['label' => $ll . '.input_type.file', 'value' => 'file'],
                    ['label' => $ll . '.input_type.date', 'value' => 'date'],
                    ['label' => $ll . '.input_type.dropdown', 'value' => 'dropdown'],
                    ['label' => $ll . '.input_type.radio', 'value' => 'radio'],
                    ['label' => $ll . '.input_type.checkbox', 'value' => 'checkbox'],
                    ['label' => $ll . '.input_type.multiple', 'value' => 'multiple'],
                ],
                'default' => 'field',
            ],
        ],
        'is_required' => ['label' => $ll . '.is_required', 'l10n_mode' => 'exclude', 'config' => ['type' => 'check', 'renderType' => 'checkboxToggle']],
        'price' => ['label' => $ll . '.price', 'l10n_mode' => 'exclude', 'config' => ['type' => 'number', 'format' => 'decimal']],
        'price_type' => [
            'label' => $ll . '.price_type',
            'l10n_mode' => 'exclude',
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
        'sku_suffix' => ['label' => $ll . '.sku_suffix', 'l10n_mode' => 'exclude', 'config' => ['type' => 'input', 'size' => 20, 'max' => 64]],
        'max_characters' => ['label' => $ll . '.max_characters', 'description' => $ll . '.zero_unlimited', 'l10n_mode' => 'exclude', 'config' => ['type' => 'number', 'range' => ['lower' => 0]]],
        'file_extensions' => ['label' => $ll . '.file_extensions', 'l10n_mode' => 'exclude', 'config' => ['type' => 'input', 'size' => 30, 'max' => 255, 'placeholder' => 'pdf,jpg,png']],
        'option_values' => [
            'label' => $ll . '.option_values',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_customoptionvalue',
                'foreign_field' => 'custom_option',
                'foreign_sortby' => 'sorting',
                'appearance' => ['useSortable' => true, 'collapseAll' => true],
            ],
        ],
    ],
    'types' => [
        'field' => ['showitem' => 'input_type, title, is_required, --palette--;;price, max_characters'],
        'area' => ['showitem' => 'input_type, title, is_required, --palette--;;price, max_characters'],
        'file' => ['showitem' => 'input_type, title, is_required, --palette--;;price, file_extensions'],
        'date' => ['showitem' => 'input_type, title, is_required, --palette--;;price'],
        'dropdown' => ['showitem' => 'input_type, title, is_required, option_values'],
        'radio' => ['showitem' => 'input_type, title, is_required, option_values'],
        'checkbox' => ['showitem' => 'input_type, title, is_required, option_values'],
        'multiple' => ['showitem' => 'input_type, title, is_required, option_values'],
    ],
    'palettes' => [
        'price' => ['showitem' => 'price, price_type, sku_suffix'],
    ],
];
