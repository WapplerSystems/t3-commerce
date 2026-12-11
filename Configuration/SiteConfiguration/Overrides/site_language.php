<?php

// Magento "store view" scope: commerce settings that differ per site language (see StoreSettings)
$GLOBALS['SiteConfiguration']['site_language']['columns']['commerceSettings'] = [
    'label' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:site_language.commerceSettings',
    'description' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:site_language.commerceSettings.description',
    'config' => [
        'type' => 'text',
        'rows' => 6,
        'cols' => 80,
        'fontFamily' => 'monospace',
        'placeholder' => "mail.from = shop-en@example.com\nmail.fromName = Example Shop\nbankDetails = Example Ltd\\nIBAN …",
    ],
];
$GLOBALS['SiteConfiguration']['site_language']['types']['1']['showitem'] .= ', commerceSettings';
