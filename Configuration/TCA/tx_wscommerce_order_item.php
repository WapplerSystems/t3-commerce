<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:order_item';
$ro = static fn(string $field, array $config = ['type' => 'input', 'size' => 30]): array => [
    'label' => $ll . '.' . $field,
    'config' => $config + ['readOnly' => true],
];

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        // no editing, hiding or deleting through FormEngine / list module (accounting data); OrderWorkflow writes directly
        'readOnly' => true,
        'label_alt' => 'quantity, sku',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'hideTable' => true,
        'typeicon_classes' => ['default' => 'actions-list'],
    ],
    'columns' => [
        'order_uid' => ['config' => ['type' => 'passthrough']],
        'title' => $ro('title'),
        'sku' => $ro('sku', ['type' => 'input', 'size' => 20]),
        'details' => $ro('details', ['type' => 'text', 'rows' => 3]),
        'quantity' => $ro('quantity', ['type' => 'number']),
        'unit_price' => $ro('unit_price', ['type' => 'number', 'format' => 'decimal']),
        'row_total' => $ro('row_total', ['type' => 'number', 'format' => 'decimal']),
        'tax_rate' => $ro('tax_rate', ['type' => 'number', 'format' => 'decimal']),
        'tax_amount' => $ro('tax_amount', ['type' => 'number', 'format' => 'decimal']),
        'discount_amount' => $ro('discount_amount', ['type' => 'number', 'format' => 'decimal']),
        'product' => $ro('product', ['type' => 'group', 'allowed' => 'tx_wscommerce_domain_model_product', 'size' => 1, 'maxitems' => 1, 'relationship' => 'manyToOne']),
    ],
    'types' => [
        '0' => ['showitem' => 'title, sku, product, details, --palette--;;amounts'],
    ],
    'palettes' => [
        'amounts' => ['showitem' => 'quantity, unit_price, row_total, discount_amount, --linebreak--, tax_rate, tax_amount'],
    ],
];
