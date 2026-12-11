<?php

// ES modules of the backend modules (import map)
return [
    'dependencies' => ['backend', 'core'],
    'imports' => [
        '@wapplersystems/commerce/' => 'EXT:ws_commerce/Resources/Public/JavaScript/Backend/',
    ],
];
