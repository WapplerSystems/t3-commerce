<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:bundleoption';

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
        'typeicon_classes' => ['default' => 'actions-list'],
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
                    ['label' => $ll . '.input_type.select', 'value' => 'select'],
                    ['label' => $ll . '.input_type.radio', 'value' => 'radio'],
                    ['label' => $ll . '.input_type.checkbox', 'value' => 'checkbox'],
                    ['label' => $ll . '.input_type.multi', 'value' => 'multi'],
                ],
                'default' => 'select',
            ],
        ],
        'is_required' => [
            'label' => $ll . '.is_required',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle', 'default' => 1],
        ],
        'selections' => [
            'label' => $ll . '.selections',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_bundleselection',
                'foreign_field' => 'bundle_option',
                'foreign_sortby' => 'sorting',
                'appearance' => ['useSortable' => true, 'collapseAll' => true],
            ],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'title, input_type, is_required, selections'],
    ],
];
