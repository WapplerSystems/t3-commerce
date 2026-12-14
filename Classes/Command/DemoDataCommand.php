<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Attribute\AttributeSetRepository;
use WapplerSystems\Commerce\Product\ProductValueService;
use WapplerSystems\Commerce\Value\ValueHistoryRepository;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * Creates a demo catalog (Resources/Private/DemoData/Catalog.php) in a new sysfolder below --pid:
 * every product type with attributes, attribute sets, categories, tier prices, custom options, links, bundles.
 * Records go through the DataHandler, attribute values through ProductValueService – the same paths the
 * backend module will use. Frontend pages with the list and detail plugins go below the folder (a listing of
 * everything plus one per category). --remove deletes the folder with everything in it (hard), so a rerun starts clean.
 */
#[AsCommand('wscommerce:demo', 'Creates (or with --remove deletes) a demo catalog with every product type')]
final class DemoDataCommand extends Command
{
    private const PRODUCT = 'tx_wscommerce_domain_model_product';
    private const ATTRIBUTE = 'tx_wscommerce_domain_model_attribute';
    private const OPTION = 'tx_wscommerce_domain_model_attributeoption';
    private const SET = 'tx_wscommerce_domain_model_attributeset';
    private const GROUP = 'tx_wscommerce_domain_model_attributegroup';
    private const LINK = 'tx_wscommerce_domain_model_downloadablelink';
    private const DEMO_FILE_FOLDER = 'commerce-demo';

    /** Tables whose records the demo creates on the demo folder, removed with --remove (children first). */
    private const FOLDER_TABLES = [
        'tx_wscommerce_domain_model_bundleselection', 'tx_wscommerce_domain_model_bundleoption',
        'tx_wscommerce_domain_model_customoptionvalue', 'tx_wscommerce_domain_model_customoption',
        'tx_wscommerce_domain_model_downloadablelink', 'tx_wscommerce_domain_model_productlink',
        'tx_wscommerce_domain_model_tierprice', self::PRODUCT, self::GROUP, self::SET, self::OPTION, self::ATTRIBUTE,
        'sys_category', 'fe_groups',
        'tx_wscommerce_domain_model_taxrate', 'tx_wscommerce_domain_model_shippingmethod', 'tx_wscommerce_domain_model_paymentmethod',
        'tx_wscommerce_domain_model_pricerule',
        // demo orders are placed into the demo folder (commerce.orderStoragePid)
        'tx_wscommerce_order_item', 'tx_wscommerce_order',
        // files of the download links (references only; the files go with --download-storage)
        'sys_file_reference',
    ];

    private int $folder = 0;
    private int $lastProduct = 0;
    /** @var array<string, int> */
    private array $pageUids = [];
    /** @var array<string, int> */
    private array $categories = [];
    /** @var array<string, int> */
    private array $groups = [];
    /** @var array<string, int> */
    private array $sets = [];
    /** @var array<string, int> product key (and "key:SKU" for variants) => uid */
    private array $products = [];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly ProductValueService $valueService,
        private readonly ValueRepository $values,
        private readonly AttributeDefinitionRepository $attributes,
        private readonly AttributeSetRepository $attributeSets,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('pid', null, InputOption::VALUE_REQUIRED, 'Page/folder below which the demo folder is created');
        $this->addOption('remove', null, InputOption::VALUE_NONE, 'Delete the demo folder and everything in it');
        $this->addOption('download-storage', null, InputOption::VALUE_REQUIRED, 'FAL storage uid (non-public!) for generated demo files of the download links; with --remove the files are deleted there');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        Bootstrap::initializeBackendAuthentication();
        $pid = (int)$input->getOption('pid');
        if ($pid <= 0) {
            $output->writeln('<error>--pid is required</error>');
            return Command::INVALID;
        }
        $data = require __DIR__ . '/../../Resources/Private/DemoData/Catalog.php';
        $existing = $this->findFolder($pid, $data['folder']);

        if ($input->getOption('remove')) {
            if ($existing === 0) {
                $output->writeln('No demo folder found.');
                return Command::SUCCESS;
            }
            $this->remove($existing, $output);
            if ((int)$input->getOption('download-storage') > 0) {
                $this->removeDemoFiles((int)$input->getOption('download-storage'), $output);
            }
            return Command::SUCCESS;
        }
        if ($existing > 0) {
            $output->writeln(sprintf('<error>Demo folder exists (page %d). Run with --remove first.</error>', $existing));
            return Command::FAILURE;
        }

        $this->folder = $this->create('pages', ['pid' => $pid, 'title' => $data['folder'], 'doktype' => 254, 'hidden' => 0]);
        $output->writeln(sprintf('Demo folder: page %d', $this->folder));
        foreach ($data['categories'] as $key => $title) {
            $this->categories[$key] = $this->create('sys_category', ['pid' => $this->folder, 'title' => $title]);
        }
        foreach ($data['customer_groups'] as $key => $title) {
            $this->groups[$key] = $this->create('fe_groups', ['pid' => $this->folder, 'title' => $title]);
        }
        $this->createAttributes($data['attributes'], $output);
        $this->createSets($data['sets']);
        $this->createProducts($data['products']);
        $this->createRelations($data['products'], $data['links']);
        $count = $this->saveValues($data['products']);
        $shopPage = $this->createPages($data['pages'], $data['categories']);
        $this->createCheckoutConfiguration($data['checkout']);
        $this->createPriceRules($data['price_rules'] ?? []);
        if ((int)$input->getOption('download-storage') > 0) {
            $output->writeln(sprintf('Demo files for download links: %d', $this->createDemoFiles((int)$input->getOption('download-storage'))));
        }

        $output->writeln(sprintf(
            'Created %d attribute sets, %d products (incl. variants), %d categories; values saved for %d products.',
            count($this->sets), count(array_unique($this->products)), count($this->categories), $count
        ));
        foreach ($this->products as $key => $uid) {
            if (!str_contains($key, ':')) {
                $output->writeln(sprintf('  %5d  %s', $uid, $key));
            }
        }
        $output->writeln(sprintf('Shop page: %d (needs the site set "wapplersystems/commerce"; routes: EXT:ws_commerce/Configuration/Routes/Default.yaml)', $shopPage));
        $output->writeln('Site settings for the demo (config/sites/<site>/settings.yaml):');
        $output->writeln(sprintf(
            "commerce:\n  detailPid: %d\n  cartPid: %d\n  checkoutPid: %d\n  accountPid: %d\n  storagePid: '%d'",
            $this->pageUids['detail'], $this->pageUids['cart'], $this->pageUids['checkout'], $this->pageUids['account'], $this->folder
        ));
        return Command::SUCCESS;
    }

    private function createAttributes(array $attributes, OutputInterface $output): void
    {
        $datamap = [];
        foreach ($attributes as $code => $definition) {
            $existing = $this->findAttribute($code);
            if ($existing !== null && $existing['frontend_input'] !== $definition['input']) {
                throw new \RuntimeException(sprintf('Attribute "%s" exists with input "%s", demo needs "%s"', $code, $existing['frontend_input'], $definition['input']), 1765100040);
            }
            $options = $existing !== null ? $this->optionLabels((int)$existing['uid']) : [];
            $newOptions = [];
            foreach ($definition['options'] ?? [] as $label => $swatch) {
                if (!isset($options[$label])) {
                    $id = 'NEW' . md5($code . $label);
                    $datamap[self::OPTION][$id] = ['pid' => $this->folder, 'label' => $label, 'swatch' => $swatch];
                    $newOptions[] = $id;
                }
            }
            if ($existing !== null) {
                $output->writeln(sprintf('  reusing attribute "%s" (%d)', $code, $existing['uid']));
                if ($newOptions !== []) {
                    // inline field on update: keep existing children, append the new ones
                    $datamap[self::ATTRIBUTE][(int)$existing['uid']] = ['options' => implode(',', [...array_values($options), ...$newOptions])];
                }
                continue;
            }
            $datamap[self::ATTRIBUTE]['NEW' . $code] = [
                'pid' => $this->folder,
                'code' => $code,
                'label' => $definition['label'],
                'frontend_input' => $definition['input'],
                'unit' => $definition['unit'] ?? '',
                'is_required' => (int)($definition['required'] ?? false),
                'is_translatable' => (int)($definition['translatable'] ?? false),
                'is_filterable' => (int)($definition['filterable'] ?? false),
                'is_searchable' => (int)($definition['searchable'] ?? false),
                'is_sortable' => (int)($definition['sortable'] ?? false),
                'is_comparable' => (int)($definition['comparable'] ?? false),
                'is_variant_axis' => (int)($definition['variant_axis'] ?? false),
                'options' => implode(',', $newOptions),
            ];
        }
        $this->process($datamap);
        $this->attributes->reset();
    }

    private function createSets(array $sets): void
    {
        foreach ($sets as $key => $set) {
            $datamap = [];
            $groupIds = [];
            foreach ($set['groups'] as $title => $codes) {
                $id = 'NEW' . md5($key . $title);
                $groupIds[] = $id;
                $datamap[self::GROUP][$id] = [
                    'pid' => $this->folder,
                    'title' => $title,
                    'attributes' => implode(',', array_map(fn(string $code) => $this->attributes->get($code)->uid, $codes)),
                ];
            }
            $datamap[self::SET]['NEWset'] = ['pid' => $this->folder, 'title' => $set['title'], 'groups' => implode(',', $groupIds)];
            $this->sets[$key] = $this->process($datamap)['NEWset'];
        }
        $this->attributeSets->reset();
    }

    /** Products with their own children (tier prices, custom options, download links); variants after the parent. */
    private function createProducts(array $products): void
    {
        foreach ($products as $key => $product) {
            $this->products[$key] = $this->createProduct($product, ['product_type' => $product['type']]);
            foreach ($product['variants'] ?? [] as $variant) {
                $this->products[$key . ':' . $variant['sku']] = $this->createProduct(
                    ['title' => $product['title'], 'set' => $product['set'], 'categories' => $product['categories'] ?? []] + $variant,
                    ['product_type' => 'simple', 'parent' => $this->products[$key], 'title' => $product['title'] . ' – ' . implode(', ', array_map(
                        fn(string|array $value) => is_array($value) ? implode('/', $value) : $value,
                        $variant['values']
                    ))]
                );
            }
        }
    }

    private function createProduct(array $product, array $fields): int
    {
        $datamap = [];
        $record = $fields + [
            // negative pid = after that record: keeps the order of the data file (a positive pid inserts at the top)
            'pid' => $this->lastProduct > 0 ? -$this->lastProduct : $this->folder,
            'title' => $product['title'],
            'sku' => $product['sku'],
            'attribute_set' => isset($product['set']) ? $this->sets[$product['set']] : 0,
            'price' => $product['price'] ?? '0',
            'special_price' => $product['special_price'] ?? null,
            'stock' => $product['stock'] ?? 0,
            'weight' => $product['weight'] ?? '0',
            'price_type' => $product['price_type'] ?? 'dynamic',
            'categories' => implode(',', array_map(fn(string $c) => $this->categories[$c], $product['categories'] ?? [])),
            'hidden' => 0,
        ];
        if ($record['special_price'] === null) {
            unset($record['special_price']);
        }
        foreach ($product['tier_prices'] ?? [] as $i => $tier) {
            $datamap['tx_wscommerce_domain_model_tierprice']['NEWtier' . $i] = [
                'pid' => $this->folder,
                'customer_group' => isset($tier['group']) ? $this->groups[$tier['group']] : 0,
                'min_qty' => $tier['min_qty'],
                'value' => $tier['value'],
                'value_type' => $tier['value_type'] ?? 'fixed',
            ];
            $record['tier_prices'][] = 'NEWtier' . $i;
        }
        foreach ($product['custom_options'] ?? [] as $i => $option) {
            $valueIds = [];
            foreach ($option['values'] ?? [] as $j => $value) {
                $datamap['tx_wscommerce_domain_model_customoptionvalue']["NEWcov{$i}x{$j}"] = ['pid' => $this->folder, 'title' => $value['title'], 'price' => $value['price'] ?? '0'];
                $valueIds[] = "NEWcov{$i}x{$j}";
            }
            $datamap['tx_wscommerce_domain_model_customoption']['NEWco' . $i] = [
                'pid' => $this->folder,
                'title' => $option['title'],
                'input_type' => $option['input_type'],
                'price' => $option['price'] ?? '0',
                'max_characters' => $option['max_characters'] ?? 0,
                'option_values' => implode(',', $valueIds),
            ];
            $record['custom_options'][] = 'NEWco' . $i;
        }
        foreach ($product['downloadable_links'] ?? [] as $i => $link) {
            $datamap['tx_wscommerce_domain_model_downloadablelink']['NEWdl' . $i] = [
                'pid' => $this->folder,
                'title' => $link['title'],
                'price' => $link['price'] ?? '0',
                'max_downloads' => $link['max_downloads'] ?? 0,
                'expiry_days' => $link['expiry_days'] ?? 0,
            ];
            $record['downloadable_links'][] = 'NEWdl' . $i;
        }
        foreach (['tier_prices', 'custom_options', 'downloadable_links'] as $inline) {
            if (isset($record[$inline])) {
                $record[$inline] = implode(',', $record[$inline]);
            }
        }
        $datamap[self::PRODUCT]['NEWproduct'] = $record;
        return $this->lastProduct = $this->process($datamap)['NEWproduct'];
    }

    /** Links, grouped parts and bundle options need the uids of other products. */
    private function createRelations(array $products, array $links): void
    {
        foreach ($products as $key => $product) {
            $datamap = [];
            $record = [];
            $linkTypes = ($links[$key] ?? []) + (isset($product['grouped']) ? ['grouped' => $product['grouped']] : []);
            foreach ($linkTypes as $type => $targets) {
                foreach ($targets as $i => $target) {
                    [$ref, $qty] = is_array($target) ? $target : [$target, 1];
                    $id = "NEWlink{$type}{$i}";
                    $datamap['tx_wscommerce_domain_model_productlink'][$id] = [
                        'pid' => $this->folder,
                        'linked_product' => $this->products[$ref],
                        'default_qty' => $qty,
                    ];
                    $record['links_' . $type][] = $id;
                }
            }
            foreach ($product['bundle_options'] ?? [] as $i => $option) {
                $selectionIds = [];
                foreach ($option['selections'] as $j => $selection) {
                    [$ref, $qty, $default, $canChange, $price] = $selection + [1 => 1, 2 => null, 3 => null, 4 => '0'];
                    $id = "NEWsel{$i}x{$j}";
                    $datamap['tx_wscommerce_domain_model_bundleselection'][$id] = [
                        'pid' => $this->folder,
                        'selection_product' => $this->products[$ref],
                        'default_qty' => $qty,
                        'is_default' => (int)($default === 'default'),
                        'can_change_qty' => (int)($canChange === 'can_change_qty'),
                        'price' => $price,
                    ];
                    $selectionIds[] = $id;
                }
                $datamap['tx_wscommerce_domain_model_bundleoption']['NEWbo' . $i] = [
                    'pid' => $this->folder,
                    'title' => $option['title'],
                    'input_type' => $option['input_type'],
                    'is_required' => (int)($option['required'] ?? false),
                    'selections' => implode(',', $selectionIds),
                ];
                $record['bundle_options'][] = 'NEWbo' . $i;
            }
            if ($record !== []) {
                $datamap[self::PRODUCT][$this->products[$key]] = array_map(static fn(array $ids) => implode(',', $ids), $record);
                $this->process($datamap);
            }
        }
    }

    private function saveValues(array $products): int
    {
        $count = 0;
        foreach ($products as $key => $product) {
            if (!empty($product['values'])) {
                $this->valueService->save($this->products[$key], $this->resolveOptions($product['values']));
                $count++;
            }
            foreach ($product['variants'] ?? [] as $variant) {
                // variants carry the parent's values plus their axis values (required attributes included)
                $this->valueService->save($this->products[$key . ':' . $variant['sku']], $this->resolveOptions($variant['values'] + ($product['values'] ?? [])));
                $count++;
            }
        }
        return $count;
    }

    /** Option labels → option uids for select/multiselect attributes. */
    private function resolveOptions(array $values): array
    {
        foreach ($values as $code => $value) {
            $attribute = $this->attributes->get($code);
            if ($attribute->backendType->value !== 'option') {
                continue;
            }
            $labels = $this->optionLabels($attribute->uid);
            $resolve = static fn(string $label) => $labels[$label] ?? throw new \RuntimeException(sprintf('Option "%s" missing for "%s"', $label, $code), 1765100041);
            $values[$code] = is_array($value) ? array_map($resolve, $value) : $resolve($value);
        }
        return $values;
    }

    /**
     * Shop page with a listing of everything, a subpage per category, a hidden detail page. Returns the shop page.
     *
     * @param array<string, string> $categoryTitles category key => title
     */
    private function createPages(array $pages, array $categoryTitles): int
    {
        $shop = $this->create('pages', ['pid' => $this->folder, 'title' => $pages['shop']['title'], 'doktype' => 1, 'hidden' => 0]);
        $detail = $this->create('pages', ['pid' => $shop, 'title' => $pages['detail']['title'], 'doktype' => 1, 'hidden' => 0, 'nav_hide' => 1]);
        $this->createListElement($shop, $pages['shop']['header'], $detail, (int)$pages['shop']['items_per_page']);
        $this->create('tt_content', ['pid' => $detail, 'CType' => 'wscommerce_productdetail', 'colPos' => 0]);
        $cart = $this->create('pages', ['pid' => $shop, 'title' => $pages['cart']['title'], 'doktype' => 1, 'hidden' => 0]);
        $this->create('tt_content', ['pid' => $cart, 'CType' => 'wscommerce_cart', 'colPos' => 0, 'header' => $pages['cart']['title']]);
        $checkout = $this->create('pages', ['pid' => $shop, 'title' => $pages['checkout']['title'], 'doktype' => 1, 'hidden' => 0, 'nav_hide' => 1]);
        $this->create('tt_content', ['pid' => $checkout, 'CType' => 'wscommerce_checkout', 'colPos' => 0, 'header' => $pages['checkout']['title']]);
        // customer account: felogin (users from the demo folder) above the account plugin
        $account = $this->create('pages', ['pid' => $shop, 'title' => $pages['account']['title'], 'doktype' => 1, 'hidden' => 0]);
        $this->create('tt_content', ['pid' => $account, 'CType' => 'wscommerce_account', 'colPos' => 0]);
        $this->create('tt_content', [
            'pid' => $account,
            'CType' => 'felogin_login',
            'colPos' => 0,
            'pi_flexform' => '<?xml version="1.0" encoding="utf-8" standalone="yes" ?><T3FlexForms><data><sheet index="sDEF"><language index="lDEF">'
                . '<field index="settings.pages"><value index="vDEF">' . $this->folder . '</value></field>'
                . '</language></sheet></data></T3FlexForms>',
        ]);
        $search = $this->create('pages', ['pid' => $shop, 'title' => $pages['search']['title'], 'doktype' => 1, 'hidden' => 0]);
        $this->create('tt_content', [
            'pid' => $search,
            'CType' => 'wscommerce_productsearch',
            'colPos' => 0,
            'pages' => (string)$this->folder,
            'pi_flexform' => '<?xml version="1.0" encoding="utf-8" standalone="yes" ?><T3FlexForms><data><sheet index="sDEF"><language index="lDEF">'
                . '<field index="settings.detailPid"><value index="vDEF">' . $detail . '</value></field>'
                . '<field index="settings.itemsPerPage"><value index="vDEF">' . (int)$pages['search']['items_per_page'] . '</value></field>'
                . '</language></sheet></data></T3FlexForms>',
        ]);
        $this->create('tt_content', ['pid' => $search, 'CType' => 'wscommerce_minicart', 'colPos' => 0]);
        $this->pageUids = ['detail' => $detail, 'cart' => $cart, 'checkout' => $checkout, 'account' => $account];
        // mini cart on shop and detail page (a positive pid inserts at the top: above the list / detail element)
        foreach ([$shop, $detail] as $page) {
            $this->create('tt_content', ['pid' => $page, 'CType' => 'wscommerce_minicart', 'colPos' => 0]);
        }
        foreach ($this->categories as $key => $category) {
            $title = $categoryTitles[$key];
            $page = $this->create('pages', ['pid' => $shop, 'title' => $title, 'doktype' => 1, 'hidden' => 0]);
            $this->createListElement($page, $title, $detail, (int)$pages['shop']['items_per_page'], [$category]);
        }
        return $shop;
    }

    /** Tax rates, shipping and payment methods in the demo folder (site setting commerce.storagePid). */
    private function createCheckoutConfiguration(array $checkout): void
    {
        $datamap = [];
        foreach ($checkout['tax_rates'] as $i => $rate) {
            $datamap['tx_wscommerce_domain_model_taxrate']['NEWtax' . $i] = ['pid' => $this->folder] + $rate;
        }
        // reversed: a positive pid inserts at the top, the data file order is the display order
        foreach (array_reverse($checkout['shipping_methods'], true) as $i => $method) {
            $datamap['tx_wscommerce_domain_model_shippingmethod']['NEWship' . $i] = ['pid' => $this->folder, 'hidden' => 0] + $method;
        }
        $shippingIds = [];
        foreach ($checkout['shipping_methods'] as $i => $method) {
            $shippingIds[$method['title']] = 'NEWship' . $i;
        }
        foreach (array_reverse($checkout['payment_methods'], true) as $i => $method) {
            // shipping methods by title → placeholders of this datamap (DataHandler resolves them)
            if (isset($method['shipping_methods'])) {
                $method['shipping_methods'] = implode(',', array_map(
                    static fn(string $title) => $shippingIds[$title] ?? throw new \RuntimeException(sprintf('Shipping method "%s" missing', $title), 1765800001),
                    $method['shipping_methods']
                ));
            }
            $datamap['tx_wscommerce_domain_model_paymentmethod']['NEWpay' . $i] = ['pid' => $this->folder, 'hidden' => 0] + $method;
        }
        $this->process($datamap);
    }

    /** Price rules; "group" and "categories" name keys of the data file. Reversed: a positive pid inserts on top. */
    private function createPriceRules(array $rules): void
    {
        $datamap = [];
        foreach (array_reverse($rules, true) as $i => $rule) {
            if (isset($rule['group'])) {
                $rule['customer_groups'] = (string)$this->groups[$rule['group']];
                unset($rule['group']);
            }
            if (isset($rule['categories'])) {
                $rule['categories'] = implode(',', array_map(fn(string $key) => $this->categories[$key], $rule['categories']));
            }
            $datamap['tx_wscommerce_domain_model_pricerule']['NEWrule' . $i] = ['pid' => $this->folder, 'hidden' => 0] + $rule;
        }
        if ($datamap !== []) {
            $this->process($datamap);
        }
    }

    /**
     * A small PDF per download link of the demo, in the folder "commerce-demo" of the given storage, referenced as
     * the link's file. The storage should be non-public: the download endpoint is the only way to the file.
     */
    private function createDemoFiles(int $storageUid): int
    {
        $storage = GeneralUtility::makeInstance(StorageRepository::class)->findByUid($storageUid)
            ?? throw new \RuntimeException(sprintf('Storage %d not found', $storageUid), 1765700001);
        $folder = $storage->hasFolder(self::DEMO_FILE_FOLDER) ? $storage->getFolder(self::DEMO_FILE_FOLDER) : $storage->createFolder(self::DEMO_FILE_FOLDER);
        $qb = $this->connectionPool->getQueryBuilderForTable(self::LINK);
        $links = $qb->select('uid', 'title')->from(self::LINK)
            ->where($qb->expr()->eq('pid', $this->folder), $qb->expr()->eq('deleted', 0))
            ->executeQuery()->fetchAllAssociative();
        $datamap = [];
        foreach ($links as $i => $link) {
            $name = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT', (string)$link['title'])), '-')) . '.pdf';
            $temp = GeneralUtility::tempnam('wsc_demo_');
            file_put_contents($temp, $this->demoPdf('Commerce Demo – ' . $link['title']));
            $file = $folder->hasFile($name) ? $storage->getFileInFolder($name, $folder) : $storage->addFile($temp, $folder, $name);
            @unlink($temp);
            $datamap['sys_file_reference']['NEWfile' . $i] = ['uid_local' => $file->getUid(), 'pid' => $this->folder];
            $datamap[self::LINK][(int)$link['uid']] = ['file' => 'NEWfile' . $i];
        }
        if ($datamap !== []) {
            $this->process($datamap);
        }
        return count($links);
    }

    private function removeDemoFiles(int $storageUid, OutputInterface $output): void
    {
        $storage = GeneralUtility::makeInstance(StorageRepository::class)->findByUid($storageUid);
        if ($storage !== null && $storage->hasFolder(self::DEMO_FILE_FOLDER)) {
            $storage->deleteFolder($storage->getFolder(self::DEMO_FILE_FOLDER), true);
            $output->writeln(sprintf('  demo files in storage %d deleted', $storageUid));
        }
    }

    /** A minimal valid one-page PDF with one line of text (no library needed). */
    private function demoPdf(string $text): string
    {
        $text = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], (string)iconv('UTF-8', 'Windows-1252//TRANSLIT', $text));
        $stream = "BT /F1 18 Tf 72 720 Td ({$text}) Tj ET";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }

    /** @param list<int> $categories */
    private function createListElement(int $page, string $header, int $detailPage, int $itemsPerPage, array $categories = []): void
    {
        $settings = ['settings.detailPid' => $detailPage, 'settings.itemsPerPage' => $itemsPerPage, 'settings.orderBy' => 'manual'];
        if ($categories !== []) {
            $settings['settings.categories'] = implode(',', $categories);
        }
        $this->create('tt_content', [
            'pid' => $page,
            'CType' => 'wscommerce_productlist',
            'colPos' => 0,
            'header' => $header,
            // the products live in the demo folder
            'pages' => (string)$this->folder,
            'pi_flexform' => ['data' => ['sDEF' => ['lDEF' => array_map(static fn($v) => ['vDEF' => (string)$v], $settings)]]],
        ]);
    }

    /**
     * NEW ids must not contain "_": the RelationHandler reads "x_12" in an inline/group value as table "x", uid 12,
     * so a child id like "NEWsel0_1" is never matched and the child keeps foreign_field = 0.
     *
     * @return array<int|string, int>
     */
    private function process(array $datamap): array
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($datamap, []);
        $dataHandler->process_datamap();
        if ($dataHandler->errorLog !== []) {
            throw new \RuntimeException('DataHandler: ' . implode(' | ', $dataHandler->errorLog), 1765100042);
        }
        return $dataHandler->substNEWwithIDs;
    }

    private function create(string $table, array $record): int
    {
        return $this->process([$table => ['NEW1' => $record]])['NEW1'];
    }

    private function remove(int $folder, OutputInterface $output): void
    {
        $connection = $this->connectionPool->getConnectionForTable(self::PRODUCT);
        $connection->transactional(function (Connection $connection) use ($folder, $output): void {
            $uids = fn(string $table): array => $connection->createQueryBuilder()
                ->select('uid')->from($table)->where('pid = ' . $folder)->executeQuery()->fetchFirstColumn();
            foreach ($uids(self::PRODUCT) as $uid) {
                $this->values->deleteForProduct((int)$uid);
                $connection->delete(ValueHistoryRepository::TABLE, ['product' => (int)$uid]);
            }
            foreach ($uids(self::ATTRIBUTE) as $uid) {
                $this->values->deleteForAttribute((int)$uid);
            }
            foreach ($uids(self::OPTION) as $uid) {
                $this->values->deleteForOption((int)$uid);
            }
            $groups = $uids(self::GROUP);
            if ($groups !== []) {
                $connection->executeStatement('DELETE FROM tx_wscommerce_attributegroup_attribute_mm WHERE uid_local IN (' . implode(',', array_map('intval', $groups)) . ')');
            }
            $rules = $uids('tx_wscommerce_domain_model_pricerule');
            if ($rules !== []) {
                $connection->executeStatement('DELETE FROM sys_category_record_mm WHERE tablenames = \'tx_wscommerce_domain_model_pricerule\' AND uid_foreign IN (' . implode(',', array_map('intval', $rules)) . ')');
                $connection->executeStatement('DELETE FROM tx_wscommerce_coupon_usage WHERE rule IN (' . implode(',', array_map('intval', $rules)) . ')');
                $connection->executeStatement('DELETE FROM tx_wscommerce_domain_model_coupon WHERE rule IN (' . implode(',', array_map('intval', $rules)) . ')');
            }
            $categories = $uids('sys_category');
            if ($categories !== []) {
                $connection->executeStatement('DELETE FROM sys_category_record_mm WHERE uid_local IN (' . implode(',', array_map('intval', $categories)) . ')');
            }
            // runtime rows of the demo orders (no pid)
            foreach ($uids('tx_wscommerce_order') as $order) {
                $connection->delete('tx_wscommerce_downloadable_purchase', ['order_uid' => (int)$order]);
                $connection->delete('tx_wscommerce_order_history', ['order_uid' => (int)$order]);
                $connection->delete('tx_wscommerce_coupon_usage', ['order_uid' => (int)$order]);
            }
            foreach (self::FOLDER_TABLES as $table) {
                $deleted = $connection->delete($table, ['pid' => $folder]);
                if ($deleted > 0) {
                    $output->writeln(sprintf('  %s: %d', $table, $deleted));
                }
            }
            // frontend pages below the folder, with their content elements
            $pages = [$folder];
            for ($level = [$folder]; $level !== [];) {
                $level = array_map('intval', $connection->createQueryBuilder()->select('uid')->from('pages')
                    ->where('pid IN (' . implode(',', $level) . ')')->executeQuery()->fetchFirstColumn());
                $pages = [...$pages, ...$level];
            }
            $pageList = implode(',', $pages);
            $content = $connection->executeStatement('DELETE FROM tt_content WHERE pid IN (' . $pageList . ')');
            $connection->executeStatement('DELETE FROM sys_refindex WHERE tablename = \'pages\' AND recuid IN (' . $pageList . ')');
            $connection->executeStatement('DELETE FROM pages WHERE uid IN (' . $pageList . ')');
            $output->writeln(sprintf('  pages: %d, tt_content: %d', count($pages), $content));
        });
        $this->attributes->reset();
        $this->attributeSets->reset();
        $output->writeln(sprintf('Removed demo folder %d. Run "referenceindex:update" to drop stale reference index rows.', $folder));
    }

    private function findFolder(int $pid, string $title): int
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('pages');
        $qb->getRestrictions()->removeAll();
        return (int)$qb->select('uid')->from('pages')
            ->where(
                $qb->expr()->eq('pid', $qb->createNamedParameter($pid, Connection::PARAM_INT)),
                $qb->expr()->eq('title', $qb->createNamedParameter($title)),
                $qb->expr()->eq('deleted', 0),
            )
            ->executeQuery()->fetchOne();
    }

    private function findAttribute(string $code): ?array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::ATTRIBUTE);
        $qb->getRestrictions()->removeAll();
        $row = $qb->select('uid', 'frontend_input')->from(self::ATTRIBUTE)
            ->where(
                $qb->expr()->eq('code', $qb->createNamedParameter($code)),
                $qb->expr()->eq('deleted', 0),
                $qb->expr()->in('sys_language_uid', [0, -1]),
            )
            ->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** @return array<string, int> label => option uid (default language, not deleted) */
    private function optionLabels(int $attribute): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::OPTION);
        $qb->getRestrictions()->removeAll();
        $rows = $qb->select('uid', 'label')->from(self::OPTION)
            ->where(
                $qb->expr()->eq('attribute', $qb->createNamedParameter($attribute, Connection::PARAM_INT)),
                $qb->expr()->eq('deleted', 0),
                $qb->expr()->in('sys_language_uid', [0, -1]),
            )
            ->orderBy('sorting')
            ->executeQuery()->fetchAllAssociative();
        return array_column(array_map(static fn(array $r) => ['label' => (string)$r['label'], 'uid' => (int)$r['uid']], $rows), 'uid', 'label');
    }
}
