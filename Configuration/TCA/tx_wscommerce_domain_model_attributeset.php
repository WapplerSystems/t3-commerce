<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:attributeset';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'rootLevel' => -1,
        'typeicon_classes' => ['default' => 'apps-pagetree-folder-contains-shop'],
    ],
    'columns' => [
        'title' => [
            'label' => $ll . '.title',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true],
        ],
        'groups' => [
            'label' => $ll . '.groups',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_attributegroup',
                'foreign_field' => 'attribute_set',
                'foreign_sortby' => 'sorting',
                'appearance' => ['useSortable' => true],
            ],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'title, groups'],
    ],
];
