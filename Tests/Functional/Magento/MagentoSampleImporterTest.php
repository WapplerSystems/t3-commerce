<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Magento;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Filesystem\Path;
use TYPO3\CMS\Core\Core\Environment;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Customer\AddressBook;
use WapplerSystems\Commerce\Magento\MagentoSampleImporter;
use WapplerSystems\Commerce\Magento\MagentoSampleOrders;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;
use WapplerSystems\Commerce\Wishlist\WishlistRepository;

/**
 * The Magento sample data importer with an excerpt of the real files (Fixtures/MagentoSample): attributes and
 * swatches, sets, products of every kind with images and links, bundle options, reviews, rules, checkout
 * configuration, the customer with address and wish list, and the sample order.
 */
final class MagentoSampleImporterTest extends CommerceTestCase
{
    private const SAMPLE = __DIR__ . '/../Fixtures/MagentoSample';

    private int $folder = 0;
    private array $stats = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/storage.csv');
        @mkdir(Environment::getPublicPath() . '/fileadmin', 0775, true);
        $this->backendUser();
        $this->getConnectionPool()->getConnectionForTable('pages')->insert('pages', ['pid' => 1, 'title' => 'Luma catalog', 'doktype' => 254, 'perms_everybody' => 31]);
        $this->folder = (int)$this->getConnectionPool()->getConnectionForTable('pages')->lastInsertId();
        $this->stats = $this->get(MagentoSampleImporter::class)->import(self::SAMPLE, $this->folder, self::SITE, 1, 0, static fn() => null);
    }

    private function product(string $sku): array
    {
        return $this->row('tx_wscommerce_domain_model_product', ['sku' => $sku, 'pid' => $this->folder, 'sys_language_uid' => 0]);
    }

    private function rowCount(string $table, array $where): int
    {
        return $this->getConnectionPool()->getConnectionForTable($table)->count('*', $table, $where + ['deleted' => 0]);
    }

    #[Test]
    public function attributesSetsAndSwatches(): void
    {
        $attributes = $this->get(AttributeDefinitionRepository::class);
        self::assertSame('select', $attributes->get('color')->frontendInput ?? null);
        $color = $this->row('tx_wscommerce_domain_model_attribute', ['code' => 'color', 'deleted' => 0]);
        self::assertSame(1, (int)$color['is_variant_axis']);
        self::assertSame('#000000', $this->row(AttributeDefinitionRepository::OPTION_TABLE, ['attribute' => (int)$color['uid'], 'label' => 'Black'])['swatch']);
        // the demo catalog has "material" as text: the multiselect of the sample gets its own code
        self::assertContains('attribute "material" exists with another type (text): imported as "material_1"', $this->stats['problems']);
        self::assertSame('multiselect', $this->row('tx_wscommerce_domain_model_attribute', ['code' => 'material_1', 'deleted' => 0])['frontend_input']);
        self::assertGreaterThan(0, $this->rowCount('tx_wscommerce_domain_model_attributeset', ['pid' => $this->folder, 'title' => 'Bag']));
    }

    #[Test]
    public function productsOfEveryKind(): void
    {
        self::assertSame(6, $this->rowCount('tx_wscommerce_domain_model_product', ['pid' => $this->folder, 'sys_language_uid' => 0]), '2 bags, hoodie + 2 variants, bundle');
        $hoodie = $this->product('MH01');
        self::assertSame(['configurable', '79.9900'], [$hoodie['product_type'], bcadd((string)$hoodie['msrp'], '0', 4)]);
        self::assertSame((int)$hoodie['uid'], (int)$this->product('MH01-XS-Black')['parent']);
        $bag = $this->product('24-MB01');
        self::assertSame('Joust Duffle Bag', $bag['title']);
        self::assertStringStartsWith('<p>', (string)$bag['description']);
        self::assertGreaterThan(0, $this->rowCount('sys_file_reference', ['tablenames' => 'tx_wscommerce_domain_model_product', 'fieldname' => 'images', 'uid_foreign' => (int)$bag['uid']]), 'image copied and referenced');
        self::assertFileExists(Environment::getPublicPath() . '/fileadmin/' . MagentoSampleImporter::IMAGE_FOLDER . '/catalog/product/m/b/mb01-blue-0.jpg');
        self::assertSame(2, $this->rowCount('tx_wscommerce_domain_model_productlink', ['product' => (int)$hoodie['uid'], 'link_type' => 'related']));
        self::assertContains('MH01: related link to unknown SKU XX-404 dropped', $this->stats['problems'], 'the row is imported nevertheless');
        // categories with their ancestors, like Magento's anchor categories
        $titles = $this->getConnectionPool()->getConnectionForTable('sys_category')->select(['title'], 'sys_category', ['pid' => $this->folder, 'deleted' => 0])->fetchFirstColumn();
        foreach (['Men', 'Tops', 'Hoodies & Sweatshirts', 'Gear', 'Bags'] as $title) {
            self::assertContains($title, $titles);
        }
        $bundle = $this->product('24-WG080');
        self::assertSame(2, $this->rowCount('tx_wscommerce_domain_model_bundleoption', ['product' => (int)$bundle['uid']]));
    }

    #[Test]
    public function reviewsRulesAndCheckoutConfiguration(): void
    {
        $bag = $this->product('24-MB01');
        self::assertGreaterThan(0, (int)$bag['rating_count'], 'reviews counted on the product');
        $free = $this->row('tx_wscommerce_domain_model_pricerule', ['pid' => $this->folder, 'rule_type' => 'cart', 'free_shipping' => 1]);
        // decoded: MySQL normalizes JSON columns (key order, spaces), MariaDB keeps the text
        self::assertContainsEquals(
            ['type' => 'cart', 'attribute' => 'subtotal', 'operator' => '>=', 'value' => '50'],
            json_decode((string)$free['conditions'], true)['conditions'] ?? []
        );
        $coupon = $this->row('tx_wscommerce_domain_model_pricerule', ['pid' => $this->folder, 'coupon_code' => 'H20']);
        self::assertSame(['percent', '70.0000'], [$coupon['action_type'], bcadd((string)$coupon['discount'], '0', 4)]);
        self::assertSame('Michigan', $this->row('tx_wscommerce_domain_model_taxrate', ['pid' => $this->folder])['region']);
        // table rate: Alaska and Hawaii share their own steps
        $mainland = $this->row('tx_wscommerce_domain_model_shippingmethod', ['pid' => $this->folder, 'title' => 'Best Way']);
        self::assertSame(["0 = 15\n50 = 10\n100 = 5", '!AK, !HI'], [str_replace("\r", '', (string)$mainland['value_rates']), $mainland['regions']]);
        $remote = $this->row('tx_wscommerce_domain_model_shippingmethod', ['pid' => $this->folder, 'title' => 'Best Way (AK, HI)']);
        self::assertSame(["0 = 20\n50 = 15\n100 = 10", 'AK, HI'], [str_replace("\r", '', (string)$remote['value_rates']), $remote['regions']]);
    }

    #[Test]
    public function customerAddressWishlistAndOrder(): void
    {
        $customer = $this->row('fe_users', ['username' => 'roni_cost@example.com']);
        self::assertSame('Veronica', $customer['first_name']);
        $address = $this->get(AddressBook::class)->findForUser((int)$customer['uid'])[0];
        self::assertSame(['MI', 'US', '6146 Honey Bluff Parkway'], [$address['region'], $address['country'], $address['street']]);
        self::assertCount(2, $this->get(WishlistRepository::class)->productsOf((int)$customer['uid'], self::SITE));

        $this->changeSiteSettings(['storagePid' => (string)$this->folder, 'countries' => 'US', 'currency' => 'USD']);
        $numbers = $this->get(MagentoSampleOrders::class)->place(self::SAMPLE, $this->site(), $this->folder, static fn() => null);
        self::assertCount(1, $numbers);
        $order = $this->row('tx_wscommerce_order', ['order_number' => $numbers[0]]);
        self::assertSame([(int)$customer['uid'], 'MI', 'refunded'], [(int)$order['fe_user'], $order['billing_region'], $order['payment_status']]);
        self::assertSame('MH01-XS-Black', $this->row('tx_wscommerce_order_item', ['order_uid' => (int)$order['uid']])['sku']);
    }

    #[Test]
    public function relativeCheckoutPathFindsEveryFile(): void
    {
        // the files found by glob() (simple products, bundle, images) were skipped silently with a relative path
        $this->getConnectionPool()->getConnectionForTable('pages')->insert('pages', ['pid' => 1, 'title' => 'Second catalog', 'doktype' => 254, 'perms_everybody' => 31]);
        $folder = (int)$this->getConnectionPool()->getConnectionForTable('pages')->lastInsertId();
        $relative = Path::makeRelative((string)realpath(self::SAMPLE), (string)getcwd());
        self::assertFalse(Path::isAbsolute($relative));
        $this->get(MagentoSampleImporter::class)->import($relative, $folder, self::SITE, 1, 0, static fn() => null);
        foreach (['24-MB01', '24-WG080', 'MH01'] as $sku) {
            self::assertNotEmpty($this->row('tx_wscommerce_domain_model_product', ['sku' => $sku, 'pid' => $folder, 'sys_language_uid' => 0]), $sku);
        }
    }
}
