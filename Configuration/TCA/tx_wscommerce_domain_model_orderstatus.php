<?php

// Own order statuses (Magento: Stores > Order Status): steps of the processing phase, e.g. "waiting for supplier".
// Records on the root level – maintained by administrators, valid for all stores.
$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:orderstatus';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'label',
        'label_alt' => 'status_key',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'rootLevel' => 1,
        'enablecolumns' => ['disabled' => 'hidden'],
        'typeicon_classes' => ['default' => 'actions-tag'],
        'security' => ['ignoreRootLevelRestriction' => false],
    ],
    'columns' => [
        'status_key' => [
            'label' => $ll . '.status_key',
            'description' => $ll . '.status_key.description',
            'config' => ['type' => 'input', 'size' => 20, 'max' => 32, 'required' => true, 'eval' => 'trim,lower,alphanum_x,unique'],
        ],
        'label' => [
            'label' => $ll . '.label',
            'description' => $ll . '.label.description',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true],
        ],
        'frontend_label' => [
            'label' => $ll . '.frontend_label',
            'description' => $ll . '.frontend_label.description',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'status_key, label, frontend_label, --div--;core.form.tabs:access, hidden'],
    ],
];
