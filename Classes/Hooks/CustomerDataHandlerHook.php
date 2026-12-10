<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Hooks;

use TYPO3\CMS\Core\DataHandling\DataHandler;
use WapplerSystems\Commerce\Customer\AddressBook;

/**
 * Personal data goes with the account: deleting a frontend user (backend, also soft delete) deletes their address
 * book. Orders stay – they are business records with their own retention.
 */
final readonly class CustomerDataHandlerHook
{
    public function __construct(private \TYPO3\CMS\Core\Database\ConnectionPool $connectionPool) {}

    public function processCmdmap_postProcess(string $command, string $table, mixed $id, mixed $value, DataHandler $dataHandler): void
    {
        if ($command === 'delete' && $table === 'fe_users' && (int)$id > 0) {
            $this->connectionPool->getConnectionForTable(AddressBook::TABLE)->delete(AddressBook::TABLE, ['fe_user' => (int)$id]);
        }
    }
}
