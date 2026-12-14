<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional;

use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use WapplerSystems\Commerce\Command\DemoDataCommand;

/**
 * Base of the shop's functional tests: the demo catalog of "wscommerce:demo" (every product type, tax rates,
 * shipping and payment methods, price rules) below a root page with the site "main". The catalog is created once per
 * test class and restored from a database snapshot before every test.
 */
abstract class CommerceTestCase extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['wapplersystems/form', 'wapplersystems/commerce'];

    /** order and customer mails are recorded in a file of the test instance (sentMails() / mailSubjects() read them) */
    protected array $configurationToUseInTestInstance = ['MAIL' => ['transport' => Fixtures\RecordingMailTransport::class, 'transport_mbox_file' => 'mails.jsonl']];

    protected const SITE = 'main';
    protected const BASE = 'https://shop.example.com/';

    /** @var array{folder: int, detail: int, cart: int, checkout: int, account: int} */
    protected static array $demo = [];

    /** Languages of the site "main" (a test class adds more, e.g. for translations). */
    protected function siteLanguages(): array
    {
        return [['title' => 'Deutsch', 'enabled' => true, 'languageId' => 0, 'base' => '/', 'locale' => 'de_DE.UTF-8', 'flag' => 'de']];
    }

    /** Site settings on top of what the demo needs (merged per test class). */
    protected function siteSettings(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withDatabaseSnapshot(function (): void {
            $this->importCSVDataSet(__DIR__ . '/Fixtures/root.csv');
            $this->backendUser();
            $tester = new CommandTester($this->get(DemoDataCommand::class));
            self::assertSame(0, $tester->execute(['--pid' => 1]), $tester->getDisplay());
            preg_match('/Demo folder: page (\d+)/', $tester->getDisplay(), $folder);
            preg_match('/detailPid: (\d+)\s+cartPid: (\d+)\s+checkoutPid: (\d+)\s+accountPid: (\d+)/', $tester->getDisplay(), $pages);
            self::$demo = ['folder' => (int)$folder[1], 'detail' => (int)$pages[1], 'cart' => (int)$pages[2], 'checkout' => (int)$pages[3], 'account' => (int)$pages[4]];
        });
        $this->writeSite();
        // absolute path in the instance, emptied for every test (the services read MAIL when they send)
        $GLOBALS['TYPO3_CONF_VARS']['MAIL']['transport_mbox_file'] = Environment::getVarPath() . '/mails.jsonl';
        @unlink($GLOBALS['TYPO3_CONF_VARS']['MAIL']['transport_mbox_file']);
    }

    /**
     * The mails sent in this test, oldest first.
     *
     * @return list<array{subject: string, to: list<string>, recipients: list<string>, raw: string}> recipients = envelope (incl. Bcc)
     */
    protected function sentMails(): array
    {
        $file = $GLOBALS['TYPO3_CONF_VARS']['MAIL']['transport_mbox_file'];
        if (!is_file($file)) {
            return [];
        }
        return array_map(static fn(string $line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    }

    /** @return list<string> subjects of the mails sent in this test, oldest first */
    protected function mailSubjects(): array
    {
        return array_column($this->sentMails(), 'subject');
    }

    /** Admin as $GLOBALS['BE_USER'], $GLOBALS['LANG'] in its language ('de' for tests of German module texts). */
    protected function backendUser(string $language = 'default'): void
    {
        $user = $this->setUpBackendUser(1);
        $user->user['lang'] = $language;
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($user);
    }

    protected function site(): Site
    {
        return $this->get(SiteFinder::class)->getSiteByIdentifier(self::SITE);
    }

    /** A frontend request on the site (cart and checkout services read site, language and the session from it). */
    protected function frontendRequest(string $path = ''): ServerRequest
    {
        $site = $this->site();
        $request = (new ServerRequest(self::BASE . ltrim($path, '/')))
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getDefaultLanguage())
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams(['HTTPS' => 'on', 'HTTP_HOST' => parse_url(self::BASE, PHP_URL_HOST), 'SCRIPT_NAME' => '/index.php']));
        $GLOBALS['TYPO3_REQUEST'] = $request;
        return $request;
    }

    /**
     * Places an order like the checkout does: cart of a fresh guest session → summary → OrderService.
     *
     * @param array<string, int> $items SKU => quantity
     * @return array<string, mixed> the order row
     */
    protected function placeOrder(array $items, string $country = 'CH', string $shipping = 'Paket Economy', string $payment = 'Vorkasse', array $data = []): array
    {
        $session = $this->get(\WapplerSystems\Commerce\Cart\CartSession::class);
        $session->initialize($this->frontendRequest('kasse'));
        $cart = $this->get(\WapplerSystems\Commerce\Cart\CartService::class);
        foreach ($items as $sku => $quantity) {
            $cart->add($this->productUid($sku), $quantity);
        }
        $checkout = \WapplerSystems\Commerce\Checkout\CheckoutData::fromArray($data + [
            'email' => 'buyer@example.org', 'terms' => 1, 'shipping_same' => 1,
            'shipping_method' => $this->methodUid('tx_wscommerce_domain_model_shippingmethod', $shipping),
            'payment_method' => $this->methodUid('tx_wscommerce_domain_model_paymentmethod', $payment),
            'billing' => ['first_name' => 'Max', 'last_name' => 'Test', 'street' => 'Weg 1', 'zip' => '8000', 'city' => 'Zürich', 'country' => $country],
        ]);
        $settings = \WapplerSystems\Commerce\Checkout\CheckoutSettings::fromSite($this->site());
        $language = $this->site()->getDefaultLanguage();
        $summary = $this->get(\WapplerSystems\Commerce\Checkout\CheckoutCalculator::class)
            ->calculate($checkout, $settings, new \WapplerSystems\Commerce\Pricing\PriceContext(), $language, false);
        return $this->get(\WapplerSystems\Commerce\Order\OrderService::class)->place($checkout, $summary, $settings, $this->site(), $language, 0)['order'];
    }

    /** Shipping / payment method of the demo folder by title. */
    protected function methodUid(string $table, string $title): int
    {
        return (int)$this->getConnectionPool()->getConnectionForTable($table)
            ->select(['uid'], $table, ['pid' => self::$demo['folder'], 'title' => $title])->fetchOne();
    }

    protected function productUid(string $sku): int
    {
        return (int)$this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->select(['uid'], 'tx_wscommerce_domain_model_product', ['sku' => $sku, 'sys_language_uid' => 0])->fetchOne();
    }

    /** @return array<string, mixed>|false */
    protected function row(string $table, array $where): array|false
    {
        $qb = $this->getConnectionPool()->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $qb->select('*')->from($table);
        foreach ($where as $field => $value) {
            $qb->andWhere($qb->expr()->eq($field, $qb->createNamedParameter($value)));
        }
        return $qb->executeQuery()->fetchAssociative();
    }

    /** Changes settings of the site "main" (below "commerce") for the rest of the test; services see them at once. */
    protected function changeSiteSettings(array $commerce): void
    {
        $this->writeSiteFiles(self::SITE, self::BASE, 1, array_replace_recursive($this->siteSettings(), $commerce));
    }

    /** A further store on root page 2 (same catalog, own settings). */
    protected function writeSecondSite(string $identifier = 'second', string $base = 'https://second.example.com/', array $settings = []): void
    {
        $this->writeSiteFiles($identifier, $base, 2, $settings);
    }

    private function writeSite(): void
    {
        $this->writeSiteFiles(self::SITE, self::BASE, 1, $this->siteSettings());
    }

    private function writeSiteFiles(string $identifier, string $base, int $root, array $settings): void
    {
        $directory = Environment::getConfigPath() . '/sites/' . $identifier;
        @mkdir($directory, 0775, true);
        file_put_contents($directory . '/config.yaml', Yaml::dump([
            'base' => $base,
            'rootPageId' => $root,
            'dependencies' => ['wapplersystems/commerce'],
            'imports' => [['resource' => 'EXT:ws_commerce/Configuration/Routes/Default.yaml']],
            'languages' => $this->siteLanguages(),
        ], 99, 2));
        file_put_contents($directory . '/settings.yaml', Yaml::dump(['commerce' => array_replace_recursive([
            'currency' => 'CHF',
            'detailPid' => self::$demo['detail'],
            'cartPid' => self::$demo['cart'],
            'checkoutPid' => self::$demo['checkout'],
            'accountPid' => self::$demo['account'],
            'storagePid' => (string)self::$demo['folder'],
            'orderNumberPrefix' => 'TEST-',
            'mail' => ['from' => 'shop@example.com', 'fromName' => 'Test Shop', 'shopEmail' => 'orders@example.com'],
        ], $settings)], 99, 2));
        // site configuration, and the page → site lookups made before the site existed
        foreach (['core', 'rootline', 'runtime'] as $cache) {
            $this->get(CacheManager::class)->getCache($cache)->flush();
        }
        $this->get(SiteFinder::class)->getAllSites(false);
    }
}
