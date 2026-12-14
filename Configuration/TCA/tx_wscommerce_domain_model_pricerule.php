<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:pricerule';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        'label_alt' => 'coupon_code',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        // order in the list = priority: the first matching rule with "stop further rules" ends the evaluation
        'sortby' => 'sorting',
        'type' => 'rule_type',
        'languageField' => 'sys_language_uid',
        'transOrigPointerField' => 'l10n_parent',
        'transOrigDiffSourceField' => 'l10n_diffsource',
        'enablecolumns' => ['disabled' => 'hidden', 'starttime' => 'starttime', 'endtime' => 'endtime'],
        'typeicon_classes' => ['default' => 'actions-tag'],
    ],
    'columns' => [
        'title' => [
            'label' => $ll . '.title',
            'description' => $ll . '.title.description',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true],
        ],
        'rule_type' => [
            'label' => $ll . '.rule_type',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => $ll . '.rule_type.catalog', 'value' => 'catalog'],
                    ['label' => $ll . '.rule_type.cart', 'value' => 'cart'],
                ],
                'default' => 'catalog',
            ],
        ],
        'stop_further' => [
            'label' => $ll . '.stop_further',
            'description' => $ll . '.stop_further.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
        ],
        'sites' => [
            'label' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:sites',
            'description' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:sites.description',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectCheckBox',
                'itemsProcFunc' => \WapplerSystems\Commerce\Tca\SiteItems::class . '->addItems',
            ],
        ],
        'customer_groups' => [
            'label' => $ll . '.customer_groups',
            'description' => $ll . '.customer_groups.description',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectMultipleSideBySide',
                'items' => [['label' => $ll . '.customer_groups.guest', 'value' => -1]],
                'foreign_table' => 'fe_groups',
                'size' => 5,
            ],
        ],
        'categories' => [
            'label' => $ll . '.categories',
            'description' => $ll . '.categories.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'category'],
        ],
        'product_types' => [
            'label' => $ll . '.product_types',
            'description' => $ll . '.empty_all',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectCheckBox',
                'itemsProcFunc' => \WapplerSystems\Commerce\Tca\ProductTypeItems::class . '->addItems',
            ],
        ],
        'skus' => [
            'label' => $ll . '.skus',
            'description' => $ll . '.skus.description',
            'l10n_mode' => 'exclude',
            'config' => ['searchable' => false, 'type' => 'text', 'rows' => 3, 'cols' => 30],
        ],
        'min_subtotal' => [
            'label' => $ll . '.min_subtotal',
            'description' => $ll . '.min_subtotal.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'nullable' => true, 'default' => null],
        ],
        'action_type' => [
            'label' => $ll . '.action_type',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => $ll . '.action_type.percent', 'value' => 'percent'],
                    ['label' => $ll . '.action_type.fixed', 'value' => 'fixed'],
                    ['label' => $ll . '.action_type.fixed_price', 'value' => 'fixed_price'],
                ],
                'default' => 'percent',
            ],
        ],
        'discount' => [
            'label' => $ll . '.discount',
            'description' => $ll . '.discount.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'range' => ['lower' => 0]],
        ],
        'max_discount' => [
            'label' => $ll . '.max_discount',
            'description' => $ll . '.max_discount.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'nullable' => true, 'default' => null],
        ],
        'free_shipping' => [
            'label' => $ll . '.free_shipping',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => $ll . '.free_shipping.0', 'value' => 0],
                    ['label' => $ll . '.free_shipping.1', 'value' => 1],
                    ['label' => $ll . '.free_shipping.2', 'value' => 2],
                ],
            ],
        ],
        'conditions' => [
            'label' => $ll . '.conditions',
            'description' => $ll . '.conditions.description',
            'l10n_mode' => 'exclude',
            'config' => ['searchable' => false, 'type' => 'json', 'renderType' => 'wscommerceRuleConditions', 'conditionMode' => 'cart'],
        ],
        'actions' => [
            'label' => $ll . '.actions',
            'description' => $ll . '.actions.description',
            'l10n_mode' => 'exclude',
            'config' => ['searchable' => false, 'type' => 'json', 'renderType' => 'wscommerceRuleConditions', 'conditionMode' => 'actions'],
        ],
        'apply_to_shipping' => [
            'label' => $ll . '.apply_to_shipping',
            'description' => $ll . '.apply_to_shipping.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
        ],
        'gift_product' => [
            'label' => $ll . '.gift_product',
            'description' => $ll . '.gift_product.description',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'group',
                'allowed' => 'tx_wscommerce_domain_model_product',
                'maxitems' => 1,
                'size' => 1,
                'fieldControl' => ['addRecord' => ['disabled' => true]],
            ],
        ],
        'gift_qty' => [
            'label' => $ll . '.gift_qty',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'range' => ['lower' => 1, 'upper' => 99], 'default' => 1],
        ],
        'discount_step' => [
            'label' => $ll . '.discount_step',
            'description' => $ll . '.discount_step.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'range' => ['lower' => 0]],
        ],
        'discount_qty' => [
            'label' => $ll . '.discount_qty',
            'description' => $ll . '.discount_qty.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'range' => ['lower' => 0]],
        ],
        'coupon_code' => [
            'label' => $ll . '.coupon_code',
            'description' => $ll . '.coupon_code.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'input', 'size' => 20, 'max' => 64, 'eval' => 'trim,upper,nospace,unique'],
            'displayCond' => 'FIELD:generated_codes:REQ:false',
        ],
        'generated_codes' => [
            'label' => $ll . '.generated_codes',
            'description' => $ll . '.generated_codes.description',
            'l10n_mode' => 'exclude',
            'onChange' => 'reload',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
        ],
        'generate_count' => [
            'label' => $ll . '.generate_count',
            'description' => $ll . '.generate_count.description',
            'l10n_mode' => 'exclude',
            'displayCond' => 'FIELD:generated_codes:REQ:true',
            'config' => ['type' => 'number', 'range' => ['lower' => 0, 'upper' => 10000], 'default' => 0],
        ],
        'generate_length' => [
            'label' => $ll . '.generate_length',
            'l10n_mode' => 'exclude',
            'displayCond' => 'FIELD:generated_codes:REQ:true',
            'config' => ['type' => 'number', 'range' => ['lower' => 6, 'upper' => 32], 'default' => 10],
        ],
        'generate_prefix' => [
            'label' => $ll . '.generate_prefix',
            'description' => $ll . '.generate_prefix.description',
            'l10n_mode' => 'exclude',
            'displayCond' => 'FIELD:generated_codes:REQ:true',
            'config' => ['searchable' => false, 'type' => 'input', 'size' => 10, 'max' => 16, 'eval' => 'trim,upper,nospace'],
        ],
        'generate_uses' => [
            'label' => $ll . '.generate_uses',
            'description' => $ll . '.generate_uses.description',
            'l10n_mode' => 'exclude',
            'displayCond' => 'FIELD:generated_codes:REQ:true',
            'config' => ['type' => 'number', 'range' => ['lower' => 0], 'default' => 1],
        ],
        'uses_total' => [
            'label' => $ll . '.uses_total',
            'description' => $ll . '.uses.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'range' => ['lower' => 0]],
        ],
        'uses_per_customer' => [
            'label' => $ll . '.uses_per_customer',
            'description' => $ll . '.uses.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'range' => ['lower' => 0]],
        ],
        'times_used' => [
            'label' => $ll . '.times_used',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'readOnly' => true],
        ],
    ],
    'types' => [
        'catalog' => ['showitem' => '--div--;core.form.tabs:general, rule_type, title, --palette--;;action_catalog, stop_further, --div--;' . $ll . '.tab.conditions, sites, customer_groups, categories, product_types, skus, --div--;core.form.tabs:access, hidden, --palette--;;time, --div--;core.form.tabs:language, sys_language_uid, l10n_parent'],
        'cart' => [
            'showitem' => '--div--;core.form.tabs:general, rule_type, title, --palette--;;action_cart, --palette--;;action_cart_pieces, actions, --palette--;' . $ll . '.palette.gift;gift, free_shipping, stop_further, --div--;' . $ll . '.tab.coupon, coupon_code, generated_codes, --palette--;' . $ll . '.palette.generate;generate, --palette--;;uses, --div--;' . $ll . '.tab.conditions, sites, customer_groups, min_subtotal, conditions, categories, product_types, skus, --div--;core.form.tabs:access, hidden, --palette--;;time, --div--;core.form.tabs:language, sys_language_uid, l10n_parent',
            // a fixed price makes no sense for a whole cart
            'columnsOverrides' => [
                'action_type' => ['config' => ['items' => [
                    ['label' => $ll . '.action_type.percent', 'value' => 'percent'],
                    ['label' => $ll . '.action_type.fixed_cart', 'value' => 'fixed'],
                    ['label' => $ll . '.action_type.fixed_item', 'value' => 'fixed_item'],
                    ['label' => $ll . '.action_type.buy_x_get_y', 'value' => 'buy_x_get_y'],
                ]]],
                'discount' => ['description' => $ll . '.discount.description_cart'],
                'categories' => ['description' => $ll . '.categories.description_cart'],
            ],
        ],
    ],
    'palettes' => [
        'action_catalog' => ['showitem' => 'action_type, discount'],
        'action_cart' => ['showitem' => 'action_type, discount, max_discount'],
        'action_cart_pieces' => ['showitem' => 'discount_step, discount_qty, apply_to_shipping'],
        'gift' => ['showitem' => 'gift_product, gift_qty'],
        'generate' => ['showitem' => 'generate_count, generate_length, generate_prefix, generate_uses'],
        'uses' => ['showitem' => 'uses_total, uses_per_customer, times_used'],
        'time' => ['showitem' => 'starttime, endtime'],
    ],
];
