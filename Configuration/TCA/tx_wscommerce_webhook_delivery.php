<?php

// One webhook event to one receiver (shown inside the webhook). Read-only except "send again".
$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:webhook_delivery';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'event',
        'label_alt' => 'reference,status,crdate',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'rootLevel' => 1,
        'adminOnly' => true,
        'hideTable' => true,
        'default_sortby' => 'uid DESC',
        'typeicon_classes' => ['default' => 'actions-envelope'],
    ],
    'columns' => [
        'webhook' => ['config' => ['type' => 'passthrough']],
        'crdate' => ['label' => $ll . '.crdate', 'config' => ['type' => 'datetime', 'readOnly' => true]],
        'event' => ['label' => $ll . '.event', 'config' => ['type' => 'input', 'readOnly' => true]],
        'event_id' => ['label' => $ll . '.event_id', 'config' => ['type' => 'input', 'readOnly' => true]],
        'reference' => ['label' => $ll . '.reference', 'config' => ['type' => 'input', 'readOnly' => true]],
        'status' => [
            'label' => $ll . '.status',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'readOnly' => true,
                'items' => [
                    ['label' => $ll . '.status.pending', 'value' => 'pending'],
                    ['label' => $ll . '.status.delivered', 'value' => 'delivered'],
                    ['label' => $ll . '.status.failed', 'value' => 'failed'],
                ],
            ],
        ],
        'attempts' => ['label' => $ll . '.attempts', 'config' => ['type' => 'number', 'readOnly' => true]],
        'next_attempt' => ['label' => $ll . '.next_attempt', 'config' => ['type' => 'datetime', 'readOnly' => true]],
        'delivered_at' => ['label' => $ll . '.delivered_at', 'config' => ['type' => 'datetime', 'readOnly' => true]],
        'response_code' => ['label' => $ll . '.response_code', 'config' => ['type' => 'number', 'readOnly' => true]],
        'duration_ms' => ['label' => $ll . '.duration_ms', 'config' => ['type' => 'number', 'readOnly' => true]],
        'response_body' => ['label' => $ll . '.response_body', 'config' => ['type' => 'text', 'readOnly' => true, 'rows' => 3]],
        'payload' => ['label' => $ll . '.payload', 'config' => ['type' => 'text', 'readOnly' => true, 'rows' => 8, 'fixedFont' => true]],
        'send_again' => [
            'label' => $ll . '.send_again',
            'description' => $ll . '.send_again.description',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
        ],
    ],
    'palettes' => [
        'result' => ['showitem' => 'status, attempts, next_attempt, --linebreak--, delivered_at, response_code, duration_ms'],
    ],
    'types' => [
        '1' => ['showitem' => 'send_again, crdate, event, event_id, reference, --palette--;;result, response_body, payload'],
    ],
];
