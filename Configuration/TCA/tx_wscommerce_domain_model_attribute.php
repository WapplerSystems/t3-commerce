<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:attribute';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'label',
        'label_alt' => 'code',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'rootLevel' => -1,
        'languageField' => 'sys_language_uid',
        'transOrigPointerField' => 'l10n_parent',
        'transOrigDiffSourceField' => 'l10n_diffsource',
        'typeicon_classes' => ['default' => 'actions-tag'],
    ],
    'columns' => [
        'code' => [
            'label' => $ll . '.code',
            'description' => $ll . '.code.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'input', 'size' => 30, 'max' => 64, 'required' => true, 'eval' => 'trim,alphanum_x,lower'],
        ],
        'label' => [
            'label' => $ll . '.label',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true],
        ],
        'frontend_input' => [
            'label' => $ll . '.frontend_input',
            'description' => $ll . '.frontend_input.description',
            'l10n_mode' => 'exclude',
            'onChange' => 'reload',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => $ll . '.frontend_input.text', 'value' => 'text'],
                    ['label' => $ll . '.frontend_input.textarea', 'value' => 'textarea'],
                    ['label' => $ll . '.frontend_input.number', 'value' => 'number'],
                    ['label' => $ll . '.frontend_input.decimal', 'value' => 'decimal'],
                    ['label' => $ll . '.frontend_input.boolean', 'value' => 'boolean'],
                    ['label' => $ll . '.frontend_input.date', 'value' => 'date'],
                    ['label' => $ll . '.frontend_input.select', 'value' => 'select'],
                    ['label' => $ll . '.frontend_input.multiselect', 'value' => 'multiselect'],
                ],
                'default' => 'text',
            ],
        ],
        'unit' => [
            'label' => $ll . '.unit',
            'config' => ['type' => 'input', 'size' => 10, 'max' => 32],
        ],
        'options' => [
            'label' => $ll . '.options',
            'displayCond' => 'FIELD:frontend_input:IN:select,multiselect',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_attributeoption',
                'foreign_field' => 'attribute',
                'foreign_sortby' => 'sorting',
                'appearance' => ['collapseAll' => true, 'useSortable' => true],
            ],
        ],
        'is_required' => ['label' => $ll . '.is_required', 'l10n_mode' => 'exclude', 'config' => ['type' => 'check', 'renderType' => 'checkboxToggle']],
        'is_translatable' => ['label' => $ll . '.is_translatable', 'l10n_mode' => 'exclude', 'config' => ['type' => 'check', 'renderType' => 'checkboxToggle']],
        'is_site_scoped' => [
            'label' => $ll . '.is_site_scoped',
            'description' => $ll . '.is_site_scoped.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
        ],
        'is_filterable' => ['label' => $ll . '.is_filterable', 'l10n_mode' => 'exclude', 'config' => ['type' => 'check', 'renderType' => 'checkboxToggle']],
        'is_searchable' => ['label' => $ll . '.is_searchable', 'l10n_mode' => 'exclude', 'config' => ['type' => 'check', 'renderType' => 'checkboxToggle']],
        'is_sortable' => ['label' => $ll . '.is_sortable', 'l10n_mode' => 'exclude', 'config' => ['type' => 'check', 'renderType' => 'checkboxToggle']],
        'is_comparable' => ['label' => $ll . '.is_comparable', 'l10n_mode' => 'exclude', 'config' => ['type' => 'check', 'renderType' => 'checkboxToggle']],
        'is_variant_axis' => [
            'label' => $ll . '.is_variant_axis',
            'l10n_mode' => 'exclude',
            'displayCond' => 'FIELD:frontend_input:=:select',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
        ],
    ],
    'types' => [
        '0' => ['showitem' => '--div--;core.form.tabs:general, code, label, frontend_input, unit, options, --div--;' . $ll . '.tab.behaviour, is_required, is_translatable, is_site_scoped, is_variant_axis, --div--;' . $ll . '.tab.search, is_filterable, is_searchable, is_sortable, is_comparable, --div--;core.form.tabs:language, sys_language_uid, l10n_parent'],
    ],
];
