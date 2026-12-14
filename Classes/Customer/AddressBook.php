<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Customer;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use WapplerSystems\Commerce\Checkout\CheckoutData;

/**
 * Address book of a customer account (fe_users): addresses with one default for billing and one for shipping. Every
 * method takes the fe_user and only touches that user's rows – a uid of somebody else's address does nothing.
 * The first address of an account becomes the default for both; deleting a default hands it to the newest address.
 */
final readonly class AddressBook
{
    public const TABLE = 'tx_wscommerce_address';
    public const FIELDS = CheckoutData::ADDRESS_FIELDS;
    private const MAX_ADDRESSES = 50;

    public function __construct(
        private ConnectionPool $connectionPool,
        private Context $context,
    ) {}

    /** @return list<array<string, mixed>> defaults first, then newest */
    public function findForUser(int $feUser): array
    {
        if ($feUser <= 0) {
            return [];
        }
        return $this->connection()->select(['*'], self::TABLE, ['fe_user' => $feUser], [], ['default_billing' => 'DESC', 'default_shipping' => 'DESC', 'uid' => 'DESC'])->fetchAllAssociative();
    }

    public function find(int $feUser, int $uid): ?array
    {
        if ($feUser <= 0 || $uid <= 0) {
            return null;
        }
        $row = $this->connection()->select(['*'], self::TABLE, ['uid' => $uid, 'fe_user' => $feUser])->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** @param 'billing'|'shipping' $type */
    public function findDefault(int $feUser, string $type): ?array
    {
        if ($feUser <= 0) {
            return null;
        }
        $row = $this->connection()->select(['*'], self::TABLE, ['fe_user' => $feUser, 'default_' . $type => 1])->fetchAssociative();
        return $row === false ? null : $row;
    }

    /**
     * Creates ($uid 0) or changes an address. Returns the uid, 0 if the account is full or the address is not theirs.
     *
     * @param array<string, string> $address
     */
    public function save(int $feUser, int $uid, array $address, bool $defaultBilling = false, bool $defaultShipping = false): int
    {
        if ($feUser <= 0) {
            return 0;
        }
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $row = ['tstamp' => $now] + self::clean($address);
        $connection = $this->connection();
        if ($uid > 0) {
            if ($this->find($feUser, $uid) === null) {
                return 0;
            }
            $connection->update(self::TABLE, $row, ['uid' => $uid, 'fe_user' => $feUser]);
        } else {
            $existing = $this->findForUser($feUser);
            if (count($existing) >= self::MAX_ADDRESSES) {
                return 0;
            }
            $connection->insert(self::TABLE, $row + ['crdate' => $now, 'fe_user' => $feUser]);
            $uid = (int)$connection->lastInsertId();
            // the first address is the default for everything
            $defaultBilling = $defaultBilling || $existing === [];
            $defaultShipping = $defaultShipping || $existing === [];
        }
        if ($defaultBilling) {
            $this->setDefault($feUser, $uid, 'billing');
        }
        if ($defaultShipping) {
            $this->setDefault($feUser, $uid, 'shipping');
        }
        return $uid;
    }

    /**
     * An address used in an order: stored unless the account already has the same one (compared without case and
     * surrounding spaces). Returns the uid of the new or existing address.
     *
     * @param array<string, string> $address
     */
    public function remember(int $feUser, array $address): int
    {
        $clean = self::clean($address);
        if ($feUser <= 0 || $clean['last_name'] === '' || $clean['street'] === '') {
            return 0;
        }
        foreach ($this->findForUser($feUser) as $row) {
            if (self::key($row) === self::key($clean)) {
                return (int)$row['uid'];
            }
        }
        return $this->save($feUser, 0, $clean);
    }

    /** @param 'billing'|'shipping' $type */
    public function setDefault(int $feUser, int $uid, string $type): bool
    {
        if (!in_array($type, ['billing', 'shipping'], true) || $this->find($feUser, $uid) === null) {
            return false;
        }
        $column = 'default_' . $type;
        $connection = $this->connection();
        $connection->update(self::TABLE, [$column => 0], ['fe_user' => $feUser]);
        $connection->update(self::TABLE, [$column => 1], ['uid' => $uid, 'fe_user' => $feUser]);
        return true;
    }

    public function delete(int $feUser, int $uid): bool
    {
        $row = $this->find($feUser, $uid);
        if ($row === null) {
            return false;
        }
        $this->connection()->delete(self::TABLE, ['uid' => $uid, 'fe_user' => $feUser]);
        // a deleted default is handed to the newest remaining address
        $newest = $this->connection()->select(['uid'], self::TABLE, ['fe_user' => $feUser], [], ['uid' => 'DESC'], 1)->fetchOne();
        foreach (['billing', 'shipping'] as $type) {
            if ((int)$row['default_' . $type] === 1 && $newest !== false) {
                $this->setDefault($feUser, (int)$newest, $type);
            }
        }
        return true;
    }

    /** @return array<string, string> the address fields of a row (for the checkout) */
    public static function fields(array $row): array
    {
        $result = [];
        foreach (self::FIELDS as $field) {
            $result[$field] = (string)($row[$field] ?? '');
        }
        return $result;
    }

    /** One line for selects and lists: "Erika Muster, Hauptstrasse 5, 8000 Zürich" */
    public static function label(array $row): string
    {
        $name = trim(($row['company'] !== '' ? $row['company'] . ', ' : '') . $row['first_name'] . ' ' . $row['last_name']);
        return $name . ', ' . $row['street'] . ', ' . trim($row['zip'] . ' ' . $row['city']) . (($row['region'] ?? '') !== '' ? ', ' . $row['region'] : '') . ($row['country'] !== '' ? ' (' . $row['country'] . ')' : '');
    }

    /** @return array<string, string> */
    private static function clean(array $address): array
    {
        $max = ['company' => 255, 'first_name' => 100, 'last_name' => 100, 'street' => 255, 'zip' => 20, 'city' => 100, 'region' => 100, 'country' => 2];
        $result = [];
        foreach (self::FIELDS as $field) {
            $value = is_scalar($address[$field] ?? null) ? (string)$address[$field] : '';
            $result[$field] = mb_substr(trim((string)preg_replace('/\p{C}/u', '', $value)), 0, $max[$field]);
        }
        $result['country'] = strtoupper($result['country']);
        $result['region'] = \WapplerSystems\Commerce\Address\Regions::normalize($result['country'], $result['region']);
        return $result;
    }

    private static function key(array $address): string
    {
        return mb_strtolower(implode('|', array_map(static fn(string $f) => trim((string)($address[$f] ?? '')), self::FIELDS)));
    }

    private function connection(): Connection
    {
        return $this->connectionPool->getConnectionForTable(self::TABLE);
    }
}
