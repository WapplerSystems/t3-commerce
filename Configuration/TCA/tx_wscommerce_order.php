<?php

/*
 * Orders: read-only in the backend for now. Status changes have consequences (stock back on cancel, download release
 * on payment, mails) and come with the backend module – an editable select here would change the status without them.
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
    foreach (['company', 'first_name', 'last_name', 'street', 'zip', 'city', 'country'] as $field) {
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
        'payment_title' => $text('payment_title'),
        'payment_provider' => $text('payment_provider', 15),
        'currency' => $text('currency', 5),
        'subtotal' => $amount('subtotal'),
        'shipping_total' => $amount('shipping_total'),
        'payment_fee' => $amount('payment_fee'),
        'tax_total' => $amount('tax_total'),
        'grand_total' => $amount('grand_total'),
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
            '--div--;' . $ll . '.tab.customer, email, phone, fe_user, --palette--;' . $ll . '.billing;billing, shipping_same, --palette--;' . $ll . '.shipping;shipping',
            '--div--;' . $ll . '.tab.methods, shipping_title, --palette--;;payment',
        ])],
    ],
    'palettes' => [
        'head' => ['showitem' => 'order_number, crdate, --linebreak--, status, payment_status'],
        'totals' => ['showitem' => 'subtotal, shipping_total, payment_fee, --linebreak--, tax_total, grand_total, currency'],
        'billing' => ['showitem' => 'billing_company, --linebreak--, billing_first_name, billing_last_name, --linebreak--, billing_street, --linebreak--, billing_zip, billing_city, billing_country'],
        'shipping' => ['showitem' => 'shipping_company, --linebreak--, shipping_first_name, shipping_last_name, --linebreak--, shipping_street, --linebreak--, shipping_zip, shipping_city, shipping_country'],
        'payment' => ['showitem' => 'payment_title, payment_provider'],
    ],
];
