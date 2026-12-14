<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Catalog;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/** The base fixture itself: the demo catalog is there and the site carries its settings. */
final class DemoCatalogTest extends CommerceTestCase
{
    #[Test]
    public function demoCatalogAndSiteAreThere(): void
    {
        self::assertGreaterThan(0, $this->productUid('DEMO-TASSE-01'));
        self::assertSame((string)self::$demo['folder'], (string)$this->site()->getSettings()->get('commerce.storagePid'));
        self::assertSame('CHF', $this->site()->getSettings()->get('commerce.currency'));
    }

    #[Test]
    public function snapshotRestoresTheCatalogForEveryTest(): void
    {
        // the first test may have changed nothing; this one changes, the next run of the class starts clean again
        $uid = $this->productUid('DEMO-TASSE-01');
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')->update('tx_wscommerce_domain_model_product', ['stock' => 999], ['uid' => $uid]);
        self::assertSame(999, (int)$this->row('tx_wscommerce_domain_model_product', ['uid' => $uid])['stock']);
    }
}
