<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'Commerce',
    'description' => 'E-commerce for TYPO3: flexible catalog with attributes and attribute sets (EAV), Meilisearch listing, cart and checkout',
    'category' => 'plugin',
    'author' => 'Sven Wappler',
    'author_company' => 'WapplerSystems',
    'state' => 'alpha',
    'version' => '0.1.0',
    'constraints' => ['depends' => ['typo3' => '14.3.0-14.4.99', 'extbase' => '14.3.0-14.4.99', 'fluid' => '14.3.0-14.4.99', 'frontend' => '14.3.0-14.4.99'], 'conflicts' => [], 'suggests' => ['scheduler' => '']],
];
