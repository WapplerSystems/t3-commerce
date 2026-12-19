<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Review;

use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\HiddenRestriction;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Product\ProductRowRepository;

/**
 * Product reviews. Approved = not hidden. Average and count of the approved reviews are kept on the product
 * (rating_average, rating_count) for listings and the structured data; recalculate() after every change.
 */
final readonly class ReviewRepository
{
    public const TABLE = 'tx_wscommerce_domain_model_review';

    public function __construct(
        private ConnectionPool $connectionPool,
        private Context $context,
        private CacheManager $cacheManager,
    ) {}

    /**
     * Approved reviews, newest first. With $language those written in that language come first (a visitor of the
     * English page reads the English reviews before the German ones); average and distribution still count all.
     *
     * @return list<array<string, mixed>>
     */
    public function findApproved(int $product, int $limit = 10, int $offset = 0, ?int $language = null): array
    {
        $qb = $this->query();
        $qb->select('uid', 'crdate', 'rating', 'title', 'text', 'author', 'verified', 'answer', 'language')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('product', $qb->createNamedParameter($product, Connection::PARAM_INT)));
        if ($language !== null) {
            $qb->addSelectLiteral('(' . $qb->quoteIdentifier('language') . ' = ' . (int)$language . ') AS ' . $qb->quoteIdentifier('own_language'))
                ->orderBy('own_language', 'DESC')
                ->addOrderBy('crdate', 'DESC');
        } else {
            $qb->orderBy('crdate', 'DESC');
        }
        return $qb->addOrderBy('uid', 'DESC')
            ->setMaxResults($limit)->setFirstResult($offset)
            ->executeQuery()->fetchAllAssociative();
    }

    /** @return array<int, int> stars (5..1) => number of approved reviews */
    public function distribution(int $product): array
    {
        $qb = $this->query();
        $rows = $qb->select('rating')->addSelectLiteral('COUNT(*) AS c')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('product', $qb->createNamedParameter($product, Connection::PARAM_INT)))
            ->groupBy('rating')
            ->executeQuery()->fetchAllAssociative();
        $result = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        foreach ($rows as $row) {
            $result[(int)$row['rating']] = (int)$row['c'];
        }
        return $result;
    }

    /** Has this customer already reviewed the product (approved or waiting)? */
    public function hasReviewed(int $product, int $feUser): bool
    {
        if ($feUser <= 0) {
            return false;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return (int)$qb->count('uid')->from(self::TABLE)
            ->where(
                $qb->expr()->eq('product', $qb->createNamedParameter($product, Connection::PARAM_INT)),
                $qb->expr()->eq('fe_user', $qb->createNamedParameter($feUser, Connection::PARAM_INT)),
            )
            ->executeQuery()->fetchOne() > 0;
    }

    /** Did the customer buy the product (or one of its variants) on this site, in an order that was not canceled? */
    public function hasBought(int $product, int $feUser, string $site): bool
    {
        if ($feUser <= 0) {
            return false;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(OrderRepository::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return (int)$qb->count('o.uid')
            ->from(OrderRepository::TABLE, 'o')
            ->join('o', OrderRepository::ITEM_TABLE, 'i', $qb->expr()->eq('i.order_uid', $qb->quoteIdentifier('o.uid')))
            ->where(
                $qb->expr()->eq('o.fe_user', $qb->createNamedParameter($feUser, Connection::PARAM_INT)),
                $qb->expr()->eq('o.site', $qb->createNamedParameter($site)),
                $qb->expr()->neq('o.status', $qb->createNamedParameter('canceled')),
                $qb->expr()->or(
                    $qb->expr()->eq('i.product', $qb->createNamedParameter($product, Connection::PARAM_INT)),
                    $qb->expr()->eq('i.parent_product', $qb->createNamedParameter($product, Connection::PARAM_INT)),
                ),
            )
            ->executeQuery()->fetchOne() > 0;
    }

    /** @param array{rating: int, title: string, text: string, author: string, fe_user: int, verified: bool, language: int, hidden: bool} $review */
    public function create(int $product, int $pid, array $review): int
    {
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        $connection->insert(self::TABLE, [
            'pid' => $pid,
            'crdate' => $now,
            'tstamp' => $now,
            'product' => $product,
            'hidden' => (int)$review['hidden'],
            'rating' => max(1, min(5, (int)$review['rating'])),
            'title' => mb_substr(trim($review['title']), 0, 120),
            'text' => mb_substr(trim($review['text']), 0, 5000),
            'author' => mb_substr(trim($review['author']), 0, 100),
            'fe_user' => $review['fe_user'],
            'verified' => (int)$review['verified'],
            'language' => $review['language'],
        ]);
        $uid = (int)$connection->lastInsertId();
        $this->recalculate($product);
        return $uid;
    }

    /** Average and count of the approved reviews onto the product (also its translations); flushes its pages. */
    public function recalculate(int $product): void
    {
        $qb = $this->query();
        $row = $qb->selectLiteral('COUNT(*) AS c', 'AVG(' . $qb->quoteIdentifier('rating') . ') AS a')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('product', $qb->createNamedParameter($product, Connection::PARAM_INT)))
            ->executeQuery()->fetchAssociative() ?: ['c' => 0, 'a' => 0];
        $count = (int)$row['c'];
        $data = ['rating_count' => $count, 'rating_average' => $count > 0 ? round((float)$row['a'], 2) : 0];
        $connection = $this->connectionPool->getConnectionForTable(ProductRowRepository::TABLE);
        $connection->update(ProductRowRepository::TABLE, $data, ['uid' => $product]);
        $connection->update(ProductRowRepository::TABLE, $data, ['l10n_parent' => $product]);
        $this->cacheManager->flushCachesInGroupByTags('pages', [ProductRowRepository::TABLE . '_' . $product]);
    }

    /** Only approved (not hidden, not deleted) reviews, whatever the context. */
    private function query(): \TYPO3\CMS\Core\Database\Query\QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction())->add(new HiddenRestriction());
        return $qb;
    }
}
