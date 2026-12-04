<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:productlink';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'linked_product',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'hideTable' => true,
        'typeicon_classes' => ['default' => 'actions-link'],
    ],
    'columns' => [
        'product' => ['config' => ['type' => 'passthrough']],
        'link_type' => ['config' => ['type' => 'passthrough']],
        'linked_product' => [
            'label' => $ll . '.linked_product',
            'config' => [
                'type' => 'group',
                'allowed' => 'tx_wscommerce_domain_model_product',
                'size' => 1,
                'maxitems' => 1,
                'minitems' => 1,
                'relationship' => 'manyToOne',
            ],
        ],
        'default_qty' => [
            'label' => $ll . '.default_qty',
            'config' => ['type' => 'number', 'format' => 'decimal', 'default' => 1],
        ],
    ],
    'types' => [
        // default_qty is only relevant for grouped products; the grouped inline field adds it via overrideChildTca.
        // (A displayCond on link_type does not work: new inline children get link_type only when saved.)
        '0' => ['showitem' => 'linked_product'],
    ],
];
