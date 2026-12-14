<?php

// Generated coupon codes of a cart rule (coupon series). Created by the generator in the rule form or by
// "wscommerce:coupon:generate"; editors can add, disable or delete single codes. The list module exports them as CSV.
$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:coupon';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'code',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        // no soft delete: the code is a unique key, a deleted code must not block it
        'default_sortby' => 'crdate DESC, uid DESC',
        'enablecolumns' => ['disabled' => 'hidden'],
        'typeicon_classes' => ['default' => 'actions-tag'],
        'searchFields' => 'code',
    ],
    'columns' => [
        'rule' => [
            'label' => $ll . '.rule',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'foreign_table' => 'tx_wscommerce_domain_model_pricerule',
                'foreign_table_where' => 'AND {#tx_wscommerce_domain_model_pricerule}.{#rule_type} = \'cart\' AND {#tx_wscommerce_domain_model_pricerule}.{#generated_codes} = 1 AND {#tx_wscommerce_domain_model_pricerule}.{#sys_language_uid} IN (-1, 0) ORDER BY {#tx_wscommerce_domain_model_pricerule}.{#title}',
                'required' => true,
                'items' => [['label' => '', 'value' => 0]],
            ],
        ],
        'code' => [
            'label' => $ll . '.code',
            'description' => $ll . '.code.description',
            'config' => ['type' => 'input', 'size' => 20, 'max' => 64, 'required' => true, 'eval' => 'trim,upper,nospace,unique'],
        ],
        'uses_total' => [
            'label' => $ll . '.uses_total',
            'description' => $ll . '.uses_total.description',
            'config' => ['type' => 'number', 'range' => ['lower' => 0], 'default' => 1],
        ],
        'times_used' => [
            'label' => $ll . '.times_used',
            'config' => ['type' => 'number', 'readOnly' => true],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'code, rule, --palette--;;uses, --div--;core.form.tabs:access, hidden'],
    ],
    'palettes' => [
        'uses' => ['showitem' => 'uses_total, times_used'],
    ],
];
