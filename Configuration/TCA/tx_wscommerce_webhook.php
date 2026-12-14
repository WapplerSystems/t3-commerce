<?php

// Outbound webhooks: shop events as signed POST requests. Root level, administrators only.
$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:webhook';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        'label_alt' => 'url',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'rootLevel' => 1,
        'adminOnly' => true,
        'enablecolumns' => ['disabled' => 'hidden'],
        'typeicon_classes' => ['default' => 'actions-link'],
    ],
    'columns' => [
        'hidden' => [
            'label' => 'LLL:EXT:core/Resources/Private/Language/locallang_general.xlf:LGL.disable',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
        ],
        'title' => [
            'label' => $ll . '.title',
            'config' => ['type' => 'input', 'size' => 40, 'max' => 255, 'required' => true],
        ],
        'url' => [
            'label' => $ll . '.url',
            'description' => $ll . '.url.description',
            'config' => ['type' => 'input', 'size' => 60, 'max' => 2048, 'required' => true, 'eval' => 'trim'],
        ],
        'events' => [
            'label' => $ll . '.events',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectCheckBox',
                'items' => array_map(
                    static fn(string $event) => ['label' => $ll . '.event.' . str_replace('.', '_', $event), 'value' => $event],
                    \WapplerSystems\Commerce\Webhook\WebhookRecorder::EVENTS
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
        'secret' => [
            'label' => $ll . '.secret',
            'description' => $ll . '.secret.description',
            'config' => ['searchable' => false, 'type' => 'input', 'readOnly' => true, 'size' => 60],
        ],
        'regenerate' => [
            'label' => $ll . '.regenerate',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
        ],
        'send_test' => [
            'label' => $ll . '.send_test',
            'description' => $ll . '.send_test.description',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
        ],
        'last_success' => [
            'label' => $ll . '.last_success',
            'config' => ['searchable' => false, 'type' => 'datetime', 'readOnly' => true],
        ],
        'failures' => [
            'label' => $ll . '.failures',
            'config' => ['type' => 'number', 'readOnly' => true],
        ],
        'last_error' => [
            'label' => $ll . '.last_error',
            'config' => ['searchable' => false, 'type' => 'text', 'readOnly' => true, 'rows' => 2],
        ],
        'deliveries' => [
            'label' => $ll . '.deliveries',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_webhook_delivery',
                'foreign_field' => 'webhook',
                'foreign_default_sortby' => 'uid DESC',
                'maxitems' => 9999,
                'appearance' => [
                    'collapseAll' => true,
                    'expandSingle' => true,
                    'enabledControls' => ['info' => true, 'new' => false, 'dragdrop' => false, 'sort' => false, 'hide' => false, 'delete' => true, 'localize' => false],
                    'showNewRecordLink' => false,
                ],
            ],
        ],
    ],
    'palettes' => [
        'signing' => ['showitem' => 'secret, --linebreak--, regenerate, send_test'],
        'state' => ['showitem' => 'last_success, failures, --linebreak--, last_error'],
    ],
    'types' => [
        '1' => ['showitem' => 'title, url, events, stores, --palette--;' . $ll . '.palette.signing;signing, --palette--;' . $ll . '.palette.state;state, --div--;' . $ll . '.deliveries, deliveries, --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:access, hidden'],
    ],
];
