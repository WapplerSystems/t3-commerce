<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Review;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Review\ReviewRepository;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Reviews are not translated: every language shows all of them. The visitor's language comes first, newest first
 * within each group; without a language it is newest first only. Hidden (unapproved) reviews never show.
 */
final class ReviewLanguageOrderTest extends CommerceTestCase
{
    private const TABLE = 'tx_wscommerce_domain_model_review';

    #[Test]
    public function reviewsInTheVisitorsLanguageComeFirst(): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable(self::TABLE);
        $product = (int)$this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->select(['uid'], 'tx_wscommerce_domain_model_product', ['sys_language_uid' => 0, 'deleted' => 0])->fetchOne();
        self::assertGreaterThan(0, $product);
        $connection->delete(self::TABLE, ['product' => $product]);
        $rows = [
            ['title' => 'de old', 'language' => 0, 'crdate' => 1000],
            ['title' => 'en old', 'language' => 1, 'crdate' => 2000],
            ['title' => 'de new', 'language' => 0, 'crdate' => 3000],
            ['title' => 'en new', 'language' => 1, 'crdate' => 4000],
            ['title' => 'en hidden', 'language' => 1, 'crdate' => 5000, 'hidden' => 1],
        ];
        foreach ($rows as $row) {
            $connection->insert(self::TABLE, $row + ['pid' => 0, 'product' => $product, 'rating' => 5, 'author' => 'A.', 'text' => 't', 'answer' => '', 'hidden' => 0]);
        }
        $repository = $this->get(ReviewRepository::class);

        self::assertSame(['en new', 'en old', 'de new', 'de old'], array_column($repository->findApproved($product, 10, 0, 1), 'title'));
        self::assertSame(['de new', 'de old', 'en new', 'en old'], array_column($repository->findApproved($product, 10, 0, 0), 'title'));
        self::assertSame(['en new', 'de new', 'en old', 'de old'], array_column($repository->findApproved($product), 'title'), 'no language: newest first');
    }
}
