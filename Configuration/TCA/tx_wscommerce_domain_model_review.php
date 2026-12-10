<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:review';

// Product reviews: written by customers in the frontend (hidden until approved when moderation is on), moderated in the
// "Reviews" tab of the product or the list module. Not translated: a review is shown in every language.
return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        'label_alt' => 'author, rating',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'default_sortby' => 'crdate DESC',
        'enablecolumns' => ['disabled' => 'hidden'],
        'typeicon_classes' => ['default' => 'actions-star'],
        'searchFields' => 'title,text,author',
    ],
    'columns' => [
        'product' => [
            'label' => $ll . '.product',
            'config' => ['type' => 'group', 'allowed' => 'tx_wscommerce_domain_model_product', 'size' => 1, 'maxitems' => 1, 'minitems' => 1],
        ],
        'hidden' => [
            'label' => $ll . '.approved',
            'config' => [
                'type' => 'check',
                'renderType' => 'checkboxToggle',
                'items' => [['label' => '', 'invertStateDisplay' => true]],
            ],
        ],
        'rating' => [
            'label' => $ll . '.rating',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => '★★★★★', 'value' => 5],
                    ['label' => '★★★★☆', 'value' => 4],
                    ['label' => '★★★☆☆', 'value' => 3],
                    ['label' => '★★☆☆☆', 'value' => 2],
                    ['label' => '★☆☆☆☆', 'value' => 1],
                ],
                'default' => 5,
            ],
        ],
        'title' => ['label' => $ll . '.title', 'config' => ['type' => 'input', 'size' => 40, 'max' => 120]],
        'text' => ['label' => $ll . '.text', 'config' => ['type' => 'text', 'rows' => 6, 'cols' => 40, 'max' => 5000]],
        'author' => ['label' => $ll . '.author', 'config' => ['type' => 'input', 'size' => 30, 'max' => 100, 'required' => true]],
        'fe_user' => [
            'label' => $ll . '.fe_user',
            'config' => ['type' => 'select', 'renderType' => 'selectSingle', 'foreign_table' => 'fe_users', 'items' => [['label' => '', 'value' => 0]], 'readOnly' => true, 'default' => 0],
        ],
        'verified' => [
            'label' => $ll . '.verified',
            'description' => $ll . '.verified.description',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle', 'readOnly' => true],
        ],
        'language' => [
            'label' => $ll . '.language',
            'config' => ['type' => 'language', 'readOnly' => true],
        ],
        'answer' => [
            'label' => $ll . '.answer',
            'description' => $ll . '.answer.description',
            'config' => ['type' => 'text', 'rows' => 3, 'cols' => 40, 'max' => 2000],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'hidden, rating, title, text, author, --palette--;;origin, answer, product'],
    ],
    'palettes' => [
        'origin' => ['showitem' => 'fe_user, verified, language'],
    ],
];
