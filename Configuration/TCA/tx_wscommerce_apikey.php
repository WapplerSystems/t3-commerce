<?php

// Keys of the shop API (Commerce API site). Root level, administrators only. The secret is shown once on creation.
$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:apikey';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        'label_alt' => 'token_prefix',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'rootLevel' => 1,
        'adminOnly' => true,
        'enablecolumns' => ['disabled' => 'hidden', 'endtime' => 'expires'],
        'typeicon_classes' => ['default' => 'actions-key'],
    ],
    'columns' => [
        'title' => [
            'label' => $ll . '.title',
            'description' => $ll . '.title.description',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true],
        ],
        'token_prefix' => [
            'label' => $ll . '.token_prefix',
            'description' => $ll . '.token_prefix.description',
            'config' => ['type' => 'input', 'readOnly' => true, 'size' => 16],
        ],
        'token_hash' => ['config' => ['type' => 'passthrough']],
        'regenerate' => [
            'label' => $ll . '.regenerate',
            'description' => $ll . '.regenerate.description',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
        ],
        'scopes' => [
            'label' => $ll . '.scopes',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectCheckBox',
                'items' => array_map(
                    static fn(string $scope) => ['label' => $ll . '.scope.' . str_replace(':', '_', $scope), 'value' => $scope],
                    \WapplerSystems\Commerce\Api\ApiKey::SCOPES
                ),
            ],
        ],
        'stores' => [
            'label' => $ll . '.stores',
            'description' => $ll . '.stores.description',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectCheckBox',
                'itemsProcFunc' => \WapplerSystems\Commerce\Tca\SiteItems::class . '->addItems',
            ],
        ],
        'be_user' => [
            'label' => $ll . '.be_user',
            'description' => $ll . '.be_user.description',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'foreign_table' => 'be_users',
                'foreign_table_where' => 'AND {#be_users}.{#username} NOT LIKE \'\\_cli\\_%\' ORDER BY {#be_users}.{#username}',
                'items' => [['label' => '', 'value' => 0]],
            ],
        ],
        'product_folder' => [
            'label' => $ll . '.product_folder',
            'description' => $ll . '.product_folder.description',
            'config' => ['type' => 'group', 'allowed' => 'pages', 'size' => 1, 'maxitems' => 1, 'relationship' => 'manyToOne'],
        ],
        'allowed_ips' => [
            'label' => $ll . '.allowed_ips',
            'description' => $ll . '.allowed_ips.description',
            'config' => ['searchable' => false, 'type' => 'text', 'rows' => 3, 'cols' => 40],
        ],
        'expires' => [
            'label' => $ll . '.expires',
            'config' => ['searchable' => false, 'type' => 'datetime'],
        ],
        'last_used' => [
            'label' => $ll . '.last_used',
            'config' => ['searchable' => false, 'type' => 'datetime', 'readOnly' => true],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'title, --palette--;;token, scopes, stores, --palette--;' . $ll . '.palette.products;products, allowed_ips, --div--;core.form.tabs:access, hidden, expires, last_used'],
    ],
    'palettes' => [
        'token' => ['showitem' => 'token_prefix, regenerate'],
        'products' => ['showitem' => 'be_user, product_folder'],
    ],
];
