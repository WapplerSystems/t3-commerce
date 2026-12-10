<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Message;

/**
 * Marker of the shop's messages on the TYPO3 message bus (Symfony Messenger). They carry ids, not data: a handler
 * loads the current state (OrderRepository) when it runs – possibly minutes later in a worker.
 *
 * Default: handled synchronously. For ERP and other slow integrations route them to the database queue and run a
 * worker, so the checkout never waits for them:
 *
 *   $GLOBALS['TYPO3_CONF_VARS']['SYS']['messenger']['routing']['WapplerSystems\Commerce\Message\*'] = 'doctrine';
 *   vendor/bin/typo3 messenger:consume doctrine
 */
interface CommerceMessage {}
