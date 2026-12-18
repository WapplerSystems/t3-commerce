<?php

declare(strict_types=1);

/*
 * Header elements as Fluid components, for any site template:
 *   <html xmlns:wsc="http://typo3.org/ns/WapplerSystems/Commerce/Components" data-namespace-typo3-fluid="true">
 *   <wsc:headerActions />  ·  <wsc:miniCart />  ·  <wsc:account />  ·  <wsc:wishlist />
 * One file per component (Resources/Private/Components/MiniCart.fluid.html). A theme overrides one by adding a
 * template path with a higher key to this collection in its own Configuration/Fluid/ComponentCollections.php.
 */
return [
    'WapplerSystems\\Commerce\\Components' => [
        'templatePaths' => [
            10 => 'EXT:ws_commerce/Resources/Private/Components',
        ],
        'templateNamePattern' => '{path}/{name}',
    ],
];
