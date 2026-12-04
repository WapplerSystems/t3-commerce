<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:attributegroup';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'rootLevel' => -1,
        'hideTable' => true,
        'typeicon_classes' => ['default' => 'actions-folder'],
    ],
    'columns' => [
        'attribute_set' => ['config' => ['type' => 'passthrough']],
        'title' => [
            'label' => $ll . '.title',
            'description' => $ll . '.title.description',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true],
        ],
        'attributes' => [
            'label' => $ll . '.attributes',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectMultipleSideBySide',
                'foreign_table' => 'tx_wscommerce_domain_model_attribute',
                'foreign_table_where' => 'AND {#tx_wscommerce_domain_model_attribute}.{#sys_language_uid} IN (-1,0)',
                'MM' => 'tx_wscommerce_attributegroup_attribute_mm',
            ],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'title, attributes'],
    ],
];
