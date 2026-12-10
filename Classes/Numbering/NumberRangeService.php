<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Numbering;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use TYPO3\CMS\Core\Database\Connection;

/**
 * Gapless numbers from a number range. Must run inside the transaction of the document (same connection): the
 * UPDATE locks the counter row until commit, and a rolled-back document gives its number back.
 */
final class NumberRangeService
{
    public const TABLE = 'tx_wscommerce_sequence';

    public function next(Connection $connection, NumberRange $range, int $timestamp): string
    {
        $name = $range->sequenceName($timestamp);
        $updated = $connection->executeStatement('UPDATE ' . self::TABLE . ' SET value = value + ? WHERE name = ?', [$range->step, $name], [Connection::PARAM_INT, Connection::PARAM_STR]);
        if ($updated === 0) {
            try {
                $connection->insert(self::TABLE, ['name' => $name, 'value' => $this->firstValue($connection, $range)]);
            } catch (UniqueConstraintViolationException) {
                // created by a parallel document in the meantime
                $connection->executeStatement('UPDATE ' . self::TABLE . ' SET value = value + ? WHERE name = ?', [$range->step, $name], [Connection::PARAM_INT, Connection::PARAM_STR]);
            }
        }
        $value = (int)$connection->executeQuery('SELECT value FROM ' . self::TABLE . ' WHERE name = ?', [$name])->fetchOne();
        return $range->format($value, $timestamp);
    }

    /** Last issued value of a range (backend display), null = nothing issued yet. */
    public function current(Connection $connection, NumberRange $range, int $timestamp): ?int
    {
        $value = $connection->executeQuery('SELECT value FROM ' . self::TABLE . ' WHERE name = ?', [$range->sequenceName($timestamp)])->fetchOne();
        return $value === false ? null : (int)$value;
    }

    /**
     * First number of a new counter: "start" – for orders without reset it continues the counter of the older
     * prefix-based numbering ("order:<prefix>"), so switching to number ranges does not reuse numbers.
     */
    private function firstValue(Connection $connection, NumberRange $range): int
    {
        if ($range->type === 'order' && $range->reset === 'never') {
            $legacy = $connection->executeQuery('SELECT value FROM ' . self::TABLE . ' WHERE name = ?', ['order:' . $range->prefix])->fetchOne();
            if ($legacy !== false) {
                return max($range->start, (int)$legacy + $range->step);
            }
        }
        return $range->start;
    }
}
