<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/** Database access for carts and cart lines. No access checks here – CartSession decides which cart is "mine". */
final class CartRepository
{
    public const CART_TABLE = 'tx_wscommerce_cart';
    public const ITEM_TABLE = 'tx_wscommerce_cart_item';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly Context $context,
    ) {}

    public function findGuestCart(string $tokenHash, string $site): ?array
    {
        if ($tokenHash === '') {
            return null;
        }
        return $this->findCartBy(['token_hash' => $tokenHash, 'fe_user' => 0, 'site' => $site]);
    }

    public function findUserCart(int $feUser, string $site): ?array
    {
        return $feUser > 0 ? $this->findCartBy(['fe_user' => $feUser, 'site' => $site]) : null;
    }

    public function findCart(int $cart): ?array
    {
        return $this->findCartBy(['uid' => $cart]);
    }

    public function create(string $tokenHash, int $feUser, string $site): int
    {
        $now = $this->now();
        $connection = $this->connection(self::CART_TABLE);
        $connection->insert(self::CART_TABLE, [
            'crdate' => $now,
            'tstamp' => $now,
            'token_hash' => $feUser > 0 ? '' : $tokenHash,
            'fe_user' => $feUser,
            'site' => $site,
        ]);
        return (int)$connection->lastInsertId();
    }

    public function assignToUser(int $cart, int $feUser): void
    {
        $this->connection(self::CART_TABLE)->update(self::CART_TABLE, ['fe_user' => $feUser, 'token_hash' => '', 'tstamp' => $this->now()], ['uid' => $cart]);
        $this->bumpRevision($cart);
    }

    public function touch(int $cart): void
    {
        $this->connection(self::CART_TABLE)->update(self::CART_TABLE, ['tstamp' => $this->now()], ['uid' => $cart]);
    }

    public function delete(int $cart): void
    {
        $this->connection(self::ITEM_TABLE)->delete(self::ITEM_TABLE, ['cart' => $cart]);
        $this->connection(self::CART_TABLE)->delete(self::CART_TABLE, ['uid' => $cart]);
    }

    /** @return list<array<string, mixed>> lines in the order they were added */
    public function findItems(int $cart): array
    {
        $qb = $this->connection(self::ITEM_TABLE)->createQueryBuilder();
        return $qb->select('*')->from(self::ITEM_TABLE)
            ->where($qb->expr()->eq('cart', $qb->createNamedParameter($cart, Connection::PARAM_INT)))
            ->orderBy('uid')
            ->executeQuery()
            ->fetchAllAssociative();
    }

    public function findItem(int $cart, int $item): ?array
    {
        $qb = $this->connection(self::ITEM_TABLE)->createQueryBuilder();
        $row = $qb->select('*')->from(self::ITEM_TABLE)
            ->where(
                $qb->expr()->eq('uid', $qb->createNamedParameter($item, Connection::PARAM_INT)),
                $qb->expr()->eq('cart', $qb->createNamedParameter($cart, Connection::PARAM_INT)),
            )
            ->executeQuery()
            ->fetchAssociative();
        return $row === false ? null : $row;
    }

    /**
     * Adds a line or increases the quantity of the identical line (same product, parent and options).
     *
     * @param array<string, string|list<int>> $options normalized custom options
     * @return int line uid
     */
    public function addOrIncrease(int $cart, int $product, int $parent, int $quantity, array $options, string $title): int
    {
        $json = $options === [] ? '' : (string)json_encode($options, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $hash = $json === '' ? '' : sha1($json);
        $connection = $this->connection(self::ITEM_TABLE);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $existing = $this->findLine($cart, $product, $parent, $hash);
            if ($existing !== null) {
                $connection->executeStatement(
                    'UPDATE ' . self::ITEM_TABLE . ' SET quantity = quantity + ?, tstamp = ? WHERE uid = ?',
                    [$quantity, $this->now(), (int)$existing['uid']],
                    [Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_INT]
                );
                $this->bumpRevision($cart);
                return (int)$existing['uid'];
            }
            try {
                $connection->insert(self::ITEM_TABLE, [
                    'crdate' => $this->now(),
                    'tstamp' => $this->now(),
                    'cart' => $cart,
                    'product' => $product,
                    'parent_product' => $parent,
                    'quantity' => $quantity,
                    'options' => $json,
                    'options_hash' => $hash,
                    'title' => mb_substr($title, 0, 255),
                ]);
                $uid = (int)$connection->lastInsertId();
                $this->bumpRevision($cart);
                return $uid;
            } catch (UniqueConstraintViolationException) {
                // a parallel request inserted the same line: increase it instead
            }
        }
        throw new \RuntimeException('Cart line could not be stored', 1765400010);
    }

    public function setQuantity(int $cart, int $item, int $quantity): void
    {
        if ($this->connection(self::ITEM_TABLE)->update(self::ITEM_TABLE, ['quantity' => $quantity, 'tstamp' => $this->now()], ['uid' => $item, 'cart' => $cart]) > 0) {
            $this->bumpRevision($cart);
        }
    }

    public function removeItem(int $cart, int $item): void
    {
        if ($this->connection(self::ITEM_TABLE)->delete(self::ITEM_TABLE, ['uid' => $item, 'cart' => $cart]) > 0) {
            $this->bumpRevision($cart);
        }
    }

    /** Moves all lines of $from into $into (identical lines are added up) and deletes $from. */
    public function merge(int $from, int $into): void
    {
        $this->connection(self::CART_TABLE)->transactional(function () use ($from, $into): void {
            foreach ($this->findItems($from) as $item) {
                $options = $item['options'] ? (array)json_decode((string)$item['options'], true) : [];
                $this->addOrIncrease($into, (int)$item['product'], (int)$item['parent_product'], (int)$item['quantity'], $options, (string)$item['title']);
            }
            $this->delete($from);
            $this->touch($into);
        });
    }

    private function bumpRevision(int $cart): void
    {
        $this->connection(self::CART_TABLE)->executeStatement(
            'UPDATE ' . self::CART_TABLE . ' SET revision = revision + 1 WHERE uid = ?', [$cart], [Connection::PARAM_INT]
        );
    }

    /** @return array{data?: array<string, mixed>, errors?: array<string, string>} checkout state on the cart */
    public function getCheckout(int $cart): array
    {
        $json = (string)($this->findCart($cart)['checkout'] ?? '');
        $state = $json === '' ? [] : json_decode($json, true);
        return is_array($state) ? $state : [];
    }

    public function setCheckout(int $cart, array $state): void
    {
        $this->connection(self::CART_TABLE)->update(self::CART_TABLE, ['checkout' => json_encode($state, JSON_UNESCAPED_UNICODE)], ['uid' => $cart]);
    }

    /** @param list<string|int> $arguments */
    public function addNotice(int $cart, string $type, string $key, array $arguments = []): void
    {
        $notices = $this->readNotices($cart);
        $notices[] = ['type' => $type, 'key' => $key, 'arguments' => array_values($arguments)];
        $this->connection(self::CART_TABLE)->update(self::CART_TABLE, ['notices' => json_encode($notices, JSON_UNESCAPED_UNICODE)], ['uid' => $cart]);
    }

    /** @return list<array{type: string, key: string, arguments: list<string|int>}> notices since the last call (and clears them) */
    public function takeNotices(int $cart): array
    {
        $notices = $this->readNotices($cart);
        if ($notices !== []) {
            $this->connection(self::CART_TABLE)->update(self::CART_TABLE, ['notices' => ''], ['uid' => $cart]);
        }
        return $notices;
    }

    public function setTokenHash(int $cart, string $tokenHash): void
    {
        $this->connection(self::CART_TABLE)->update(self::CART_TABLE, ['token_hash' => $tokenHash], ['uid' => $cart]);
    }

    /** Deletes guest carts untouched for $guestDays and customer carts untouched for $customerDays. Returns the count. */
    public function deleteStale(int $guestDays, int $customerDays): int
    {
        $now = $this->now();
        $qb = $this->connection(self::CART_TABLE)->createQueryBuilder();
        $carts = $qb->select('uid')->from(self::CART_TABLE)
            ->where($qb->expr()->or(
                $qb->expr()->and(
                    $qb->expr()->eq('fe_user', 0),
                    $qb->expr()->lt('tstamp', $qb->createNamedParameter($now - $guestDays * 86400, Connection::PARAM_INT)),
                ),
                $qb->expr()->and(
                    $qb->expr()->gt('fe_user', 0),
                    $qb->expr()->lt('tstamp', $qb->createNamedParameter($now - $customerDays * 86400, Connection::PARAM_INT)),
                ),
            ))
            ->executeQuery()
            ->fetchFirstColumn();
        foreach (array_chunk(array_map(intval(...), $carts), 500) as $chunk) {
            $this->connection(self::ITEM_TABLE)->executeStatement(
                'DELETE FROM ' . self::ITEM_TABLE . ' WHERE cart IN (?)', [$chunk], [Connection::PARAM_INT_ARRAY]
            );
            $this->connection(self::CART_TABLE)->executeStatement(
                'DELETE FROM ' . self::CART_TABLE . ' WHERE uid IN (?)', [$chunk], [Connection::PARAM_INT_ARRAY]
            );
        }
        return count($carts);
    }

    private function findLine(int $cart, int $product, int $parent, string $hash): ?array
    {
        $qb = $this->connection(self::ITEM_TABLE)->createQueryBuilder();
        $row = $qb->select('uid')->from(self::ITEM_TABLE)
            ->where(
                $qb->expr()->eq('cart', $qb->createNamedParameter($cart, Connection::PARAM_INT)),
                $qb->expr()->eq('product', $qb->createNamedParameter($product, Connection::PARAM_INT)),
                $qb->expr()->eq('parent_product', $qb->createNamedParameter($parent, Connection::PARAM_INT)),
                $qb->expr()->eq('options_hash', $qb->createNamedParameter($hash)),
            )
            ->executeQuery()
            ->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** @param array<string, string|int> $criteria */
    private function findCartBy(array $criteria): ?array
    {
        $qb = $this->connection(self::CART_TABLE)->createQueryBuilder();
        $qb->select('*')->from(self::CART_TABLE);
        foreach ($criteria as $field => $value) {
            $qb->andWhere($qb->expr()->eq($field, $qb->createNamedParameter($value, is_int($value) ? Connection::PARAM_INT : Connection::PARAM_STR)));
        }
        // a customer could own two carts after a race on first login: always take the oldest
        $row = $qb->orderBy('uid')->setMaxResults(1)->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** @return list<array{type: string, key: string, arguments: list<string|int>}> */
    private function readNotices(int $cart): array
    {
        $qb = $this->connection(self::CART_TABLE)->createQueryBuilder();
        $json = (string)$qb->select('notices')->from(self::CART_TABLE)
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($cart, Connection::PARAM_INT)))
            ->executeQuery()->fetchOne();
        $notices = $json === '' ? [] : json_decode($json, true);
        return is_array($notices) ? $notices : [];
    }

    private function connection(string $table): Connection
    {
        return $this->connectionPool->getConnectionForTable($table);
    }

    private function now(): int
    {
        return (int)$this->context->getPropertyFromAspect('date', 'timestamp');
    }
}
