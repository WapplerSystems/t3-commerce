<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Magento;

use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * An English store for the Magento sample data: root page with a product list, one page per category (the category
 * tree of the import), product, cart, checkout, account and search page, the storage folder and the site
 * configuration (USD, USA, the shop settings).
 */
final readonly class MagentoStoreBuilder
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private SiteWriter $siteWriter,
        private SiteFinder $siteFinder,
    ) {}

    /** Root page and storage folder. @return array{root: int, folder: int} */
    public function createRoot(string $title): array
    {
        $root = $this->create('pages', ['pid' => 0, 'title' => $title, 'doktype' => 1, 'is_siteroot' => 1, 'hidden' => 0, 'slug' => '/']);
        $folder = $this->create('pages', ['pid' => $root, 'title' => $title . ' catalog', 'doktype' => 254, 'hidden' => 0]);
        return ['root' => $root, 'folder' => $folder];
    }

    /**
     * Pages below the root (call after the import: the category pages follow its categories) and the site.
     *
     * @param list<string> $sets site sets the store depends on (layout set of the installation + wapplersystems/commerce)
     * @return array<string, int> page uids
     */
    public function createStore(string $identifier, string $base, int $root, int $folder, array $sets): array
    {
        $detail = $this->create('pages', ['pid' => $root, 'title' => 'Product', 'doktype' => 1, 'hidden' => 0, 'nav_hide' => 1]);
        $this->create('tt_content', ['pid' => $detail, 'CType' => 'wscommerce_productdetail', 'colPos' => 0]);
        $this->listElement($root, 'Hot Sellers', $detail, $folder, []);

        $categories = $this->connectionPool->getConnectionForTable('sys_category')
            ->select(['uid', 'parent', 'title'], 'sys_category', ['pid' => $folder, 'deleted' => 0, 'sys_language_uid' => 0], [], ['uid' => 'ASC'])->fetchAllAssociative();
        // pages in the order of the category tree; a positive pid puts a new page on top, so create in reverse
        $pageOf = [0 => $root];
        $byParent = [];
        foreach ($categories as $category) {
            $byParent[(int)$category['parent']][] = $category;
        }
        $walk = function (int $parent) use (&$walk, &$pageOf, $byParent, $detail, $folder): void {
            foreach (array_reverse($byParent[$parent] ?? []) as $category) {
                $page = $this->create('pages', ['pid' => $pageOf[$parent], 'title' => (string)$category['title'], 'doktype' => 1, 'hidden' => 0]);
                $this->listElement($page, (string)$category['title'], $detail, $folder, [(int)$category['uid']]);
                $pageOf[(int)$category['uid']] = $page;
            }
            foreach ($byParent[$parent] ?? [] as $category) {
                $walk((int)$category['uid']);
            }
        };
        $walk(0);

        $search = $this->create('pages', ['pid' => $root, 'title' => 'Search', 'doktype' => 1, 'hidden' => 0, 'nav_hide' => 1]);
        $this->create('tt_content', ['pid' => $search, 'CType' => 'wscommerce_productsearch', 'colPos' => 0, 'pages' => (string)$folder, 'pi_flexform' => $this->flexForm(['settings.detailPid' => $detail, 'settings.itemsPerPage' => 12])]);
        $account = $this->create('pages', ['pid' => $root, 'title' => 'My Account', 'doktype' => 1, 'hidden' => 0, 'nav_hide' => 1]);
        $this->create('tt_content', ['pid' => $account, 'CType' => 'wscommerce_account', 'colPos' => 0]);
        $this->create('tt_content', ['pid' => $account, 'CType' => 'felogin_login', 'colPos' => 0, 'pi_flexform' => $this->flexForm(['settings.pages' => $folder])]);
        $checkout = $this->create('pages', ['pid' => $root, 'title' => 'Checkout', 'doktype' => 1, 'hidden' => 0, 'nav_hide' => 1]);
        $this->create('tt_content', ['pid' => $checkout, 'CType' => 'wscommerce_checkout', 'colPos' => 0, 'header' => 'Checkout']);
        $cart = $this->create('pages', ['pid' => $root, 'title' => 'Shopping Cart', 'doktype' => 1, 'hidden' => 0, 'nav_hide' => 1]);
        $this->create('tt_content', ['pid' => $cart, 'CType' => 'wscommerce_cart', 'colPos' => 0, 'header' => 'Shopping Cart']);
        foreach ([$root, $detail] as $page) {
            $this->create('tt_content', ['pid' => $page, 'CType' => 'wscommerce_minicart', 'colPos' => 0]);
        }

        $this->siteWriter->write($identifier, [
            'base' => $base,
            'rootPageId' => $root,
            'websiteTitle' => 'Luma',
            'dependencies' => array_values(array_unique([...$sets, 'wapplersystems/commerce'])),
            'imports' => [['resource' => 'EXT:ws_commerce/Configuration/Routes/Default.yaml']],
            'languages' => [[
                'title' => 'English', 'enabled' => true, 'languageId' => 0, 'base' => '/', 'locale' => 'en_US.UTF-8',
                'navigationTitle' => 'English', 'flag' => 'us', 'hreflang' => 'en-US', 'websiteTitle' => '',
            ]],
        ]);
        $this->siteWriter->writeSettings($identifier, ['commerce' => [
            'currency' => 'USD',
            'countries' => 'US',
            // US prices are net, sales tax is added at checkout
            'pricesIncludeTax' => false,
            'tax' => ['originCountry' => 'US'],
            'storagePid' => (string)$folder,
            'detailPid' => $detail,
            'cartPid' => $cart,
            'checkoutPid' => $checkout,
            'accountPid' => $account,
            'orderNumberPrefix' => 'LUMA-',
            'reviews' => ['enabled' => true, 'who' => 'everyone'],
        ]]);
        $this->siteFinder->getAllSites(false);
        return ['root' => $root, 'detail' => $detail, 'cart' => $cart, 'checkout' => $checkout, 'account' => $account, 'search' => $search];
    }

    private function listElement(int $page, string $header, int $detail, int $folder, array $categories): void
    {
        $settings = ['settings.detailPid' => $detail, 'settings.itemsPerPage' => 12, 'settings.orderBy' => 'manual'];
        if ($categories !== []) {
            $settings['settings.categories'] = implode(',', $categories);
        }
        $this->create('tt_content', ['pid' => $page, 'CType' => 'wscommerce_productlist', 'colPos' => 0, 'header' => $header, 'pages' => (string)$folder, 'pi_flexform' => $this->flexForm($settings)]);
    }

    private function flexForm(array $settings): array
    {
        return ['data' => ['sDEF' => ['lDEF' => array_map(static fn($v) => ['vDEF' => (string)$v], $settings)]]];
    }

    private function create(string $table, array $record): int
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([$table => ['NEW1' => $record]], []);
        $dataHandler->process_datamap();
        if ($dataHandler->errorLog !== []) {
            throw new \RuntimeException('DataHandler: ' . implode(' | ', $dataHandler->errorLog), 1797300101);
        }
        return (int)$dataHandler->substNEWwithIDs['NEW1'];
    }
}
