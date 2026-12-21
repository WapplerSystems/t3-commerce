<?php

/*
 * Orders: read-only in FormEngine. Status changes have consequences (stock back on cancel, mails, events) and are
 * made in the backend module "Shop > Orders" (OrderWorkflow) – an editable select here would skip them.
 */
$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:order';
$text = static fn(string $field, int $size = 30): array => [
    'label' => $ll . '.' . $field,
    'config' => ['type' => 'input', 'size' => $size, 'readOnly' => true],
];
$amount = static fn(string $field): array => [
    'label' => $ll . '.' . $field,
    'config' => ['type' => 'number', 'format' => 'decimal', 'readOnly' => true],
];
$address = [];
foreach (['billing', 'shipping'] as $type) {
    foreach (['company', 'first_name', 'last_name', 'street', 'zip', 'city', 'region', 'country'] as $field) {
        $address[$type . '_' . $field] = [
            'label' => $ll . '.address.' . $field,
            'config' => ['type' => 'input', 'size' => $field === 'zip' || $field === 'country' ? 8 : 30, 'readOnly' => true],
        ];
    }
}

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'order_number',
        // no editing, hiding or deleting through FormEngine / list module (accounting data); OrderWorkflow writes directly
        'readOnly' => true,
        'label_alt' => 'billing_last_name, grand_total',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'default_sortby' => 'crdate DESC',
        'typeicon_classes' => ['default' => 'actions-document'],
    ],
    'columns' => [
        'crdate' => [
            'label' => $ll . '.crdate',
            'config' => ['type' => 'datetime', 'readOnly' => true],
        ],
        'order_number' => $text('order_number', 20),
        'status' => [
            'label' => $ll . '.status',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'readOnly' => true,
                'items' => array_map(static fn(string $s) => ['label' => $ll . '.status.' . $s, 'value' => $s], ['new', 'processing', 'shipped', 'completed', 'canceled']),
            ],
        ],
        'payment_status' => [
            'label' => $ll . '.payment_status',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'readOnly' => true,
                'items' => array_map(static fn(string $s) => ['label' => $ll . '.payment_status.' . $s, 'value' => $s], ['pending', 'paid', 'failed', 'refunded']),
            ],
        ],
        'email' => $text('email'),
        'phone' => $text('phone', 20),
        'fe_user' => [
            'label' => $ll . '.fe_user',
            'config' => ['type' => 'group', 'allowed' => 'fe_users', 'size' => 1, 'maxitems' => 1, 'readOnly' => true, 'relationship' => 'manyToOne'],
        ],
        ...$address,
        'shipping_same' => [
            'label' => $ll . '.shipping_same',
            'config' => ['type' => 'check', 'readOnly' => true],
        ],
        'shipping_title' => $text('shipping_title'),
        'tracking_number' => $text('tracking_number'),
        'paid_at' => ['label' => $ll . '.paid_at', 'config' => ['type' => 'datetime', 'readOnly' => true]],
        'shipped_at' => ['label' => $ll . '.shipped_at', 'config' => ['type' => 'datetime', 'readOnly' => true]],
        'completed_at' => ['label' => $ll . '.completed_at', 'config' => ['type' => 'datetime', 'readOnly' => true]],
        'canceled_at' => ['label' => $ll . '.canceled_at', 'config' => ['type' => 'datetime', 'readOnly' => true]],
        'payment_title' => $text('payment_title'),
        'payment_provider' => $text('payment_provider', 15),
        'sepa_account_holder' => $text('sepa_account_holder') + ['displayCond' => 'FIELD:payment_provider:=:sepa'],
        'sepa_iban' => $text('sepa_iban', 34) + ['displayCond' => 'FIELD:payment_provider:=:sepa'],
        'sepa_mandate_reference' => $text('sepa_mandate_reference', 35) + ['displayCond' => 'FIELD:payment_provider:=:sepa'],
        'sepa_mandate_date' => ['label' => $ll . '.sepa_mandate_date', 'displayCond' => 'FIELD:payment_provider:=:sepa', 'config' => ['type' => 'datetime', 'format' => 'date', 'readOnly' => true]],
        'sepa_exported_at' => ['label' => $ll . '.sepa_exported_at', 'displayCond' => 'FIELD:payment_provider:=:sepa', 'config' => ['type' => 'datetime', 'readOnly' => true]],
        'currency' => $text('currency', 5),
        'subtotal' => $amount('subtotal'),
        'discount_total' => $amount('discount_total'),
        'coupon_code' => $text('coupon_code', 15),
        'shipping_total' => $amount('shipping_total'),
        'payment_fee' => $amount('payment_fee'),
        'tax_total' => $amount('tax_total'),
        'grand_total' => $amount('grand_total'),
        'buyer_reference' => $text('buyer_reference'),
        'buyer_vat_id' => $text('buyer_vat_id', 20),
        'created_by' => [
            'label' => $ll . '.created_by',
            // select, not group: a group field would make the analyzer want a text column (permanent diff)
            'config' => ['type' => 'select', 'renderType' => 'selectSingle', 'foreign_table' => 'be_users', 'items' => [['label' => '', 'value' => 0]], 'default' => 0, 'readOnly' => true],
        ],
        'reverse_charge' => [
            'label' => $ll . '.reverse_charge',
            'config' => ['type' => 'check', 'readOnly' => true],
        ],
        'comment' => [
            'label' => $ll . '.comment',
            'config' => ['type' => 'text', 'rows' => 3, 'readOnly' => true],
        ],
        'items' => [
            'label' => $ll . '.items',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_order_item',
                'foreign_field' => 'order_uid',
                'readOnly' => true,
                'appearance' => ['collapseAll' => true, 'enabledControls' => ['info' => true, 'new' => false, 'dragdrop' => false, 'sort' => false, 'hide' => false, 'delete' => false, 'localize' => false]],
            ],
        ],
    ],
    'types' => [
        '0' => ['showitem' => implode(', ', [
            '--div--;' . $ll . '.tab.order, --palette--;;head, items, --palette--;;totals, comment',
            '--div--;' . $ll . '.tab.customer, email, phone, fe_user, buyer_reference, buyer_vat_id, reverse_charge, created_by, --palette--;' . $ll . '.billing;billing, shipping_same, --palette--;' . $ll . '.shipping;shipping',
            '--div--;' . $ll . '.tab.methods, shipping_title, tracking_number, --palette--;;payment, --palette--;' . $ll . '.sepa;sepa, --palette--;;dates',
        ])],
    ],
    'palettes' => [
        'head' => ['showitem' => 'order_number, crdate, --linebreak--, status, payment_status'],
        'totals' => ['showitem' => 'subtotal, discount_total, coupon_code, --linebreak--, shipping_total, payment_fee, --linebreak--, tax_total, grand_total, currency'],
        'billing' => ['showitem' => 'billing_company, --linebreak--, billing_first_name, billing_last_name, --linebreak--, billing_street, --linebreak--, billing_zip, billing_city, billing_region, billing_country'],
        'shipping' => ['showitem' => 'shipping_company, --linebreak--, shipping_first_name, shipping_last_name, --linebreak--, shipping_street, --linebreak--, shipping_zip, shipping_city, shipping_region, shipping_country'],
        'payment' => ['showitem' => 'payment_title, payment_provider'],
        'sepa' => ['showitem' => 'sepa_account_holder, sepa_iban, --linebreak--, sepa_mandate_reference, sepa_mandate_date, sepa_exported_at'],
        'dates' => ['showitem' => 'paid_at, shipped_at, --linebreak--, completed_at, canceled_at'],
    ],
];
