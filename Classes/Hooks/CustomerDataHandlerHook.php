<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Hooks;

use TYPO3\CMS\Core\DataHandling\DataHandler;
use WapplerSystems\Commerce\Customer\CustomerDataService;

/**
 * Personal data goes with the account: deleting a frontend user in the backend (also soft delete) erases what the
 * shop keeps about them like the self-deletion in the account does (CustomerDataService::erase) – address book,
 * wishlist, product alerts, carts; reviews lose their author. Orders and their records stay for the retention period,
 * no longer linked to the account. The fe_users row itself is the DataHandler's job.
 */
final readonly class CustomerDataHandlerHook
{
    public function __construct(private CustomerDataService $customerData) {}

    public function processCmdmap_postProcess(string $command, string $table, mixed $id, mixed $value, DataHandler $dataHandler): void
    {
        if ($command === 'delete' && $table === 'fe_users' && (int)$id > 0) {
            $this->customerData->erase((int)$id, false);
        }
    }
}
