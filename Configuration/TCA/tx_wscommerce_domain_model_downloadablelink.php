<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:downloadablelink';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'hideTable' => true,
        'languageField' => 'sys_language_uid',
        'transOrigPointerField' => 'l10n_parent',
        'transOrigDiffSourceField' => 'l10n_diffsource',
        'typeicon_classes' => ['default' => 'actions-download'],
    ],
    'columns' => [
        'product' => ['config' => ['type' => 'passthrough']],
        'title' => [
            'label' => $ll . '.title',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true],
        ],
        'file' => [
            'label' => $ll . '.file',
            'description' => $ll . '.file.description',
            'config' => ['type' => 'file', 'maxitems' => 1, 'minitems' => 1],
        ],
        'sample' => [
            'label' => $ll . '.sample',
            'config' => ['type' => 'file', 'maxitems' => 1],
        ],
        'price' => [
            'label' => $ll . '.price',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal'],
        ],
        'max_downloads' => [
            'label' => $ll . '.max_downloads',
            'description' => $ll . '.zero_unlimited',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'range' => ['lower' => 0]],
        ],
        'expiry_days' => [
            'label' => $ll . '.expiry_days',
            'description' => $ll . '.zero_unlimited',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'range' => ['lower' => 0]],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'title, file, sample, --palette--;;limits'],
    ],
    'palettes' => [
        'limits' => ['showitem' => 'price, max_downloads, expiry_days'],
    ],
];
