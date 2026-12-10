<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use TYPO3\CMS\Core\Database\Connection;

/**
 * Gapless order numbers: prefix + 6 digits. Must run inside the order transaction (on the same connection): the
 * UPDATE locks the counter row until commit, and a rolled-back order gives its number back.
 */
final class OrderNumberGenerator
{
    private const TABLE = 'tx_wscommerce_sequence';

    public function next(Connection $connection, string $prefix): string
    {
        $name = 'order:' . $prefix;
        $updated = $connection->executeStatement('UPDATE ' . self::TABLE . ' SET value = value + 1 WHERE name = ?', [$name]);
        if ($updated === 0) {
            try {
                $connection->insert(self::TABLE, ['name' => $name, 'value' => 1]);
            } catch (UniqueConstraintViolationException) {
                // created by a parallel order in the meantime
                $connection->executeStatement('UPDATE ' . self::TABLE . ' SET value = value + 1 WHERE name = ?', [$name]);
            }
        }
        $value = (int)$connection->executeQuery('SELECT value FROM ' . self::TABLE . ' WHERE name = ?', [$name])->fetchOne();
        return $prefix . str_pad((string)$value, 6, '0', STR_PAD_LEFT);
    }
}
