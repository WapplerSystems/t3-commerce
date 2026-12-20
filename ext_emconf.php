<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'T3 Commerce – Online-Shop',
    'description' => 'E-commerce for TYPO3 v14: catalog with attribute sets (EAV) and all Magento product types, cart, checkout and order processing, invoices (ZUGFeRD/XRechnung, Swiss QR bill), payment providers (PayPal, Stripe), multi-store, Meilisearch product search, REST API and webhooks',
    'category' => 'plugin',
    'author' => 'Sven Wappler',
    'author_company' => 'WapplerSystems',
    'state' => 'alpha',
    'version' => '14.0.1',
    'constraints' => [
        'depends' => [
            'php' => '8.3.0-8.5.99',
            'typo3' => '14.3.0-14.4.99',
            'core' => '14.3.0-14.4.99',
            'backend' => '14.3.0-14.4.99',
            'extbase' => '14.3.0-14.4.99',
            'fluid' => '14.3.0-14.4.99',
            'frontend' => '14.3.0-14.4.99',
            // wapplersystems/form (fork of EXT:form): shop forms – checkout, returns, product options
            'form' => '14.3.25-14.4.99',
        ],
        'conflicts' => [],
        'suggests' => ['scheduler' => '', 'seo' => '', 'felogin' => '', 'dashboard' => ''],
    ],
];
