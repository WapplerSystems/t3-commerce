<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Customer;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use WapplerSystems\Commerce\Customer\AddressBook;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/** Personal data goes with the account: deleting a frontend user deletes its address book. */
final class AddressBookTest extends CommerceTestCase
{
    #[Test]
    public function deletingTheFrontendUserDeletesTheAddressBook(): void
    {
        $this->backendUser();
        $connection = $this->getConnectionPool()->getConnectionForTable('fe_users');
        $connection->insert('fe_users', ['pid' => self::$demo['folder'], 'username' => 'address-test', 'password' => 'x', 'tstamp' => time(), 'crdate' => time()]);
        $user = (int)$connection->lastInsertId();
        $book = $this->get(AddressBook::class);
        $book->save($user, 0, ['first_name' => 'A', 'last_name' => 'B', 'street' => 'C 1', 'zip' => '1', 'city' => 'D', 'country' => 'CH']);
        self::assertCount(1, $book->findForUser($user));

        $dataHandler = $this->get(DataHandler::class);
        $dataHandler->start([], ['fe_users' => [$user => ['delete' => 1]]]);
        $dataHandler->process_cmdmap();
        self::assertSame([], $dataHandler->errorLog);
        self::assertCount(0, $book->findForUser($user));
    }
}
