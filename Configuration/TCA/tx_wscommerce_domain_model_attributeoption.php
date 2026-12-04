<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:attributeoption';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'label',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'rootLevel' => -1,
        'hideTable' => true,
        'languageField' => 'sys_language_uid',
        'transOrigPointerField' => 'l10n_parent',
        'transOrigDiffSourceField' => 'l10n_diffsource',
        'typeicon_classes' => ['default' => 'actions-list'],
    ],
    'columns' => [
        'attribute' => ['config' => ['type' => 'passthrough']],
        'label' => [
            'label' => $ll . '.label',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true],
        ],
        'swatch' => [
            'label' => $ll . '.swatch',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'color', 'nullable' => true, 'default' => null],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'label, swatch, --div--;core.form.tabs:language, sys_language_uid, l10n_parent'],
    ],
];
