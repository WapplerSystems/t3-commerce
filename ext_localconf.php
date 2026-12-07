<?php

defined('TYPO3') or die();

// copy values with the product, remove them on hard delete (the value tables have no foreign keys)
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass']['ws_commerce']
    = \WapplerSystems\Commerce\Hooks\DataHandlerValueHook::class;
