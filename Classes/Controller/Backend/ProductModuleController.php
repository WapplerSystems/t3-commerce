<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller\Backend;

use Doctrine\DBAL\ArrayParameterType;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use WapplerSystems\Commerce\Product\ProductImages;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\ProductType\ProductTypeRegistry;

/**
 * Products of the folder chosen in the page tree (Magento: Catalog > Products): main products with search (title,
 * SKU – also of variants), filters, sorting and pages; configurable products with the price range and the stock of
 * their variants. Editing opens the product form (FormEngine, with the attribute tabs of the product's set).
 */
#[AsController]
final readonly class ProductModuleController
{
    private const ROUTE = 'commerce_products';
    private const PER_PAGE = 50;
    private const LL = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:';
    private const TABLE = ProductRowRepository::TABLE;
    private const SORTS = ['title', 'sku', 'price', 'stock', 'crdate'];

    public function __construct(
        private ModuleTemplateFactory $moduleTemplateFactory,
        private ConnectionPool $connectionPool,
        private UriBuilder $uriBuilder,
        private ProductTypeRegistry $types,
        private ProductImages $images,
        private \WapplerSystems\Commerce\Product\VariantMatrix $variantMatrix,
        private \TYPO3\CMS\Backend\Template\Components\ComponentFactory $componentFactory,
    ) {}

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $params = array_merge($request->getQueryParams(), (array)($request->getParsedBody() ?? []));
        $id = (int)($params['id'] ?? 0);
        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle($this->label('mlang_products.title'));
        $page = $id > 0 ? BackendUtility::readPageAccess($id, $this->user()->getPagePermsClause(Permission::PAGE_SHOW)) : false;
        if ($page !== false && $page !== []) {
            $view->getDocHeaderComponent()->setPageBreadcrumb($page);
        }
        if ($page === false || $page === [] || !$this->user()->check('tables_select', self::TABLE)) {
            $view->assign('noAccess', $id > 0);
            return $view->renderResponse('Backend/Product/Index');
        }
        return match ((string)($params['action'] ?? '')) {
            'variants' => $this->variants($view, $request, $id, (int)($params['product'] ?? 0), $params),
            default => $this->list($view, $request, $id, $params),
        };
    }

    /**
     * Variant matrix of a configurable product: two axes as a grid (rows × columns), otherwise one row per variant with
     * its axis values. Read only: each variant opens in the product form.
     */
    private function variants(ModuleTemplate $view, ServerRequestInterface $request, int $id, int $product, array $params): ResponseInterface
    {
        $parent = $this->rows([$product], $id)[$product] ?? null;
        $back = $this->back($request, $params, $id);
        if ($parent === null || $parent['product_type'] !== 'configurable') {
            return new RedirectResponse($back);
        }
        $returnUrl = $this->url(['id' => $id, 'action' => 'variants', 'product' => $product, 'returnUrl' => $back]);
        $matrix = $this->variantMatrix->build($parent, fn(array $variant) => ['editUrl' => $this->recordUrl(['edit' => [self::TABLE => [(int)$variant['uid'] => 'edit']], 'returnUrl' => $returnUrl])]);
        $backButton = $this->componentFactory->createLinkButton()
            ->setHref($back)
            ->setTitle($this->label('back'))
            ->setShowLabelText(true)
            ->setIcon(GeneralUtility::makeInstance(\TYPO3\CMS\Core\Imaging\IconFactory::class)->getIcon('actions-view-go-back', \TYPO3\CMS\Core\Imaging\IconSize::SMALL));
        $view->getDocHeaderComponent()->getButtonBar()->addButton($backButton);
        $view->assignMultiple([
            'id' => $id,
            'product' => ['uid' => $product, 'title' => (string)$parent['title'], 'sku' => (string)$parent['sku'], 'editUrl' => $this->recordUrl(['edit' => [self::TABLE => [$product => 'edit']], 'returnUrl' => $returnUrl])],
            'axes' => $matrix['axes'],
            'grid' => $matrix['grid'],
            'variants' => $matrix['variants'],
        ]);
        return $view->renderResponse('Backend/Product/Variants');
    }

    /**
     * Products (main products and variants) of the folder by uid; others are ignored.
     *
     * @param list<int> $uids
     * @return array<int, array<string, mixed>>
     */
    private function rows(array $uids, int $id): array
    {
        $uids = array_values(array_filter(array_unique($uids)));
        if ($uids === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $qb->select('*')->from(self::TABLE)
            ->where($qb->expr()->in('uid', $qb->createNamedParameter($uids, ArrayParameterType::INTEGER)), $qb->expr()->eq('pid', $qb->createNamedParameter($id, Connection::PARAM_INT)))
            ->executeQuery()->fetchAllAssociative();
        return array_column($rows, null, 'uid');
    }

    /** Where the back button leads: the list the user came from (local URLs only), otherwise the folder's list. */
    private function back(ServerRequestInterface $request, array $params, int $id): string
    {
        $url = GeneralUtility::sanitizeLocalUrl((string)($params['returnUrl'] ?? ''), $request);
        return $url !== '' ? $url : $this->url(['id' => $id]);
    }

    /** @return array{search: string, type: string, set: int, category: int, stock: string, visibility: int, status: string, sort: string, dir: string} */
    private function filter(array $params): array
    {
        return [
            'search' => mb_substr(trim((string)($params['search'] ?? '')), 0, 100),
            'type' => $this->types->has((string)($params['type'] ?? '')) ? (string)$params['type'] : '',
            'set' => max(0, (int)($params['set'] ?? 0)),
            'category' => max(0, (int)($params['category'] ?? 0)),
            'stock' => in_array($params['stock'] ?? '', ['in', 'out'], true) ? (string)$params['stock'] : '',
            'visibility' => in_array((int)($params['visibility'] ?? 0), [1, 2, 3, 4], true) ? (int)$params['visibility'] : 0,
            'status' => in_array($params['status'] ?? '', ['active', 'hidden'], true) ? (string)$params['status'] : '',
            'sort' => in_array($params['sort'] ?? '', self::SORTS, true) ? (string)$params['sort'] : 'title',
            'dir' => ($params['dir'] ?? '') === 'desc' ? 'desc' : 'asc',
        ];
    }

    private function list(ModuleTemplate $view, ServerRequestInterface $request, int $id, array $params): ResponseInterface
    {
        $filter = $this->filter($params);
        $count = (int)$this->query($id, $filter)->count('p.uid')->executeQuery()->fetchOne();
        $pages = max(1, (int)ceil($count / self::PER_PAGE));
        $current = min($pages, max(1, (int)($params['page'] ?? 1)));
        $qb = $this->query($id, $filter)->select('p.*')->setMaxResults(self::PER_PAGE)->setFirstResult(($current - 1) * self::PER_PAGE);
        $this->sort($qb, $filter);
        $rows = $qb->executeQuery()->fetchAllAssociative();

        $variants = $this->variantFigures(array_map(static fn(array $r) => (int)$r['uid'], array_filter($rows, static fn(array $r) => $r['product_type'] === 'configurable')));
        $images = $this->images->first($rows);
        $sets = $this->titles('tx_wscommerce_domain_model_attributeset');
        $typeLabels = array_map(fn($type) => $this->languageService()->sL($type->getLabel()) ?: $type->getIdentifier(), $this->types->all());
        $returnUrl = $this->url(['id' => $id, 'page' => $current] + $this->active($filter));
        $products = [];
        foreach ($rows as $row) {
            $uid = (int)$row['uid'];
            $variant = $variants[$uid] ?? null;
            $products[] = [
                'uid' => $uid,
                'title' => (string)$row['title'],
                'typeLabel' => $typeLabels[(string)$row['product_type']] ?? (string)$row['product_type'],
                'sku' => (string)$row['sku'],
                'type' => (string)$row['product_type'],
                'set' => $sets[(int)$row['attribute_set']] ?? '',
                'thumbnail' => self::thumbnail($images[$uid] ?? null),
                'hidden' => (bool)$row['hidden'],
                'visibility' => (int)$row['visibility'],
                // own price, or the range of the variants
                'price' => $variant !== null ? $variant['min_price'] : (string)$row['price'],
                'priceTo' => $variant !== null && bccomp($variant['max_price'], $variant['min_price'], 4) !== 0 ? $variant['max_price'] : '',
                'specialPrice' => $row['special_price'] !== null && $variant === null ? (string)$row['special_price'] : '',
                'stock' => $variant !== null ? $variant['stock'] : (int)$row['stock'],
                'tracksStock' => $variant !== null || ($this->types->has((string)$row['product_type']) && $this->types->get((string)$row['product_type'])->hasOwnStock()),
                'variantCount' => $variant['count'] ?? 0,
                'editUrl' => $this->recordUrl(['edit' => [self::TABLE => [$uid => 'edit']], 'returnUrl' => $returnUrl]),
                'variantsUrl' => $variant !== null ? $this->url(['id' => $id, 'action' => 'variants', 'product' => $uid, 'returnUrl' => $returnUrl]) : '',
            ];
        }
        $view->assignMultiple([
            'id' => $id,
            'products' => $products,
            'count' => $count,
            'filter' => $filter,
            'types' => $typeLabels,
            'sets' => $sets,
            'categories' => $this->categories($id),
            'formUrl' => $this->url(['id' => $id]),
            'sortUrls' => $this->sortUrls($id, $filter),
            'canEdit' => $this->user()->check('tables_modify', self::TABLE),
            'newUrls' => $this->newUrls($id, $returnUrl),
            'pagination' => [
                'current' => $current,
                'pages' => $pages,
                'previous' => $current > 1 ? $this->url(['id' => $id, 'page' => $current - 1] + $this->active($filter)) : null,
                'next' => $current < $pages ? $this->url(['id' => $id, 'page' => $current + 1] + $this->active($filter)) : null,
            ],
        ]);
        return $view->renderResponse('Backend/Product/List');
    }

    /** Main products of the folder (default language) with the filters; hidden ones included. */
    private function query(int $id, array $filter): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $qb->from(self::TABLE, 'p')->where(
            $qb->expr()->eq('p.pid', $qb->createNamedParameter($id, Connection::PARAM_INT)),
            $qb->expr()->eq('p.parent', 0),
            $qb->expr()->in('p.sys_language_uid', [0, -1]),
        );
        if ($filter['search'] !== '') {
            $like = $qb->createNamedParameter('%' . $qb->escapeLikeWildcards($filter['search']) . '%');
            $variant = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
            $variant->getRestrictions()->removeAll()->add(new DeletedRestriction());
            $variant->select('v.parent')->from(self::TABLE, 'v')->where($variant->expr()->gt('v.parent', 0), $variant->expr()->like('v.sku', $like));
            $qb->andWhere($qb->expr()->or(
                $qb->expr()->like('p.title', $like),
                $qb->expr()->like('p.sku', $like),
                $qb->expr()->in('p.uid', $variant->getSQL()),
            ));
        }
        if ($filter['type'] !== '') {
            $qb->andWhere($qb->expr()->eq('p.product_type', $qb->createNamedParameter($filter['type'])));
        }
        if ($filter['set'] > 0) {
            $qb->andWhere($qb->expr()->eq('p.attribute_set', $qb->createNamedParameter($filter['set'], Connection::PARAM_INT)));
        }
        if ($filter['category'] > 0) {
            $mm = $this->connectionPool->getQueryBuilderForTable('sys_category_record_mm');
            $mm->select('mm.uid_foreign')->from('sys_category_record_mm', 'mm')->where(
                $mm->expr()->eq('mm.tablenames', $qb->createNamedParameter(self::TABLE)),
                $mm->expr()->eq('mm.fieldname', $qb->createNamedParameter('categories')),
                $mm->expr()->eq('mm.uid_local', $qb->createNamedParameter($filter['category'], Connection::PARAM_INT)),
            );
            $qb->andWhere($qb->expr()->in('p.uid', $mm->getSQL()));
        }
        if ($filter['visibility'] > 0) {
            $qb->andWhere($qb->expr()->eq('p.visibility', $qb->createNamedParameter($filter['visibility'], Connection::PARAM_INT)));
        }
        if ($filter['status'] !== '') {
            $qb->andWhere($qb->expr()->eq('p.hidden', $filter['status'] === 'hidden' ? 1 : 0));
        }
        if ($filter['stock'] !== '') {
            // available: own stock or backorders; configurable: a variant like that
            $available = '(p.stock > 0 OR p.backorders = 1 OR EXISTS (SELECT 1 FROM ' . self::TABLE . ' a WHERE a.parent = p.uid AND a.deleted = 0 AND (a.stock > 0 OR a.backorders = 1)))';
            $own = $this->ownStockTypes();
            $tracked = $qb->expr()->in('p.product_type', $qb->createNamedParameter([...$own, 'configurable'], ArrayParameterType::STRING));
            // $available is a constant expression (table name and fixed conditions), no input in it
            // nosemgrep: typo3-raw-sql-from-input
            $qb->andWhere($filter['stock'] === 'in' ? $qb->expr()->or($available, $qb->expr()->notIn('p.product_type', $qb->createNamedParameter([...$own, 'configurable'], ArrayParameterType::STRING))) : $qb->expr()->and($tracked, 'NOT ' . $available));
        }
        return $qb;
    }

    private function sort(QueryBuilder $qb, array $filter): void
    {
        $dir = strtoupper($filter['dir']);
        match ($filter['sort']) {
            'sku' => $qb->orderBy('p.sku', $dir),
            // configurable: the cheapest variant / the stock of all variants
            'price' => $qb->addSelectLiteral("CASE WHEN p.product_type = 'configurable' THEN (SELECT MIN(v.price) FROM " . self::TABLE . ' v WHERE v.parent = p.uid AND v.deleted = 0) ELSE p.price END AS sort_value')->orderBy('sort_value', $dir),
            'stock' => $qb->addSelectLiteral("CASE WHEN p.product_type = 'configurable' THEN (SELECT SUM(v.stock) FROM " . self::TABLE . ' v WHERE v.parent = p.uid AND v.deleted = 0) ELSE p.stock END AS sort_value')->orderBy('sort_value', $dir),
            'crdate' => $qb->orderBy('p.crdate', $dir),
            default => $qb->orderBy('p.title', $dir),
        };
        $qb->addOrderBy('p.uid', $dir);
    }

    /**
     * Price range, stock sum and number of the variants of these configurable products, in one query.
     *
     * @param list<int> $parents
     * @return array<int, array{min_price: string, max_price: string, stock: int, count: int}>
     */
    private function variantFigures(array $parents): array
    {
        if ($parents === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $qb->select('parent')
            ->addSelectLiteral('MIN(' . $qb->quoteIdentifier('price') . ') AS min_price', 'MAX(' . $qb->quoteIdentifier('price') . ') AS max_price', 'SUM(' . $qb->quoteIdentifier('stock') . ') AS stock', 'COUNT(*) AS count')
            ->from(self::TABLE)
            ->where($qb->expr()->in('parent', $qb->createNamedParameter($parents, ArrayParameterType::INTEGER)), $qb->expr()->in('sys_language_uid', [0, -1]))
            ->groupBy('parent')
            ->executeQuery()->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            $result[(int)$row['parent']] = ['min_price' => (string)$row['min_price'], 'max_price' => (string)$row['max_price'], 'stock' => (int)$row['stock'], 'count' => (int)$row['count']];
        }
        return $result;
    }

    /** @return list<string> */
    private function ownStockTypes(): array
    {
        return array_values(array_filter(array_keys($this->types->all()), fn(string $type) => $this->types->get($type)->hasOwnStock()));
    }

    /** @return array<int, string> uid => title (attribute sets are shared by all folders) */
    private function titles(string $table): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return array_column($qb->select('uid', 'title')->from($table)->orderBy('title')->executeQuery()->fetchAllAssociative(), 'title', 'uid');
    }

    /** Categories the products of the folder use, as paths ("Men › Tops › Jackets"). @return array<int, string> */
    private function categories(int $id): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_category');
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $all = $qb->select('uid', 'parent', 'title')->from('sys_category')->where($qb->expr()->in('sys_language_uid', [0, -1]))->executeQuery()->fetchAllAssociative();
        $byUid = array_column($all, null, 'uid');
        $used = $this->connectionPool->getQueryBuilderForTable('sys_category_record_mm');
        $uids = $used->selectLiteral('DISTINCT mm.uid_local')->from('sys_category_record_mm', 'mm')
            ->join('mm', self::TABLE, 'p', $used->expr()->eq('p.uid', $used->quoteIdentifier('mm.uid_foreign')))
            ->where(
                $used->expr()->eq('mm.tablenames', $used->createNamedParameter(self::TABLE)),
                $used->expr()->eq('p.pid', $used->createNamedParameter($id, Connection::PARAM_INT)),
            )
            ->executeQuery()->fetchFirstColumn();
        $paths = [];
        foreach ($uids as $uid) {
            $path = [];
            for ($current = (int)$uid, $guard = 0; $current > 0 && isset($byUid[$current]) && $guard < 20; $guard++) {
                array_unshift($path, (string)$byUid[$current]['title']);
                $current = (int)$byUid[$current]['parent'];
            }
            $paths[(int)$uid] = implode(' › ', $path);
        }
        asort($paths);
        return $paths;
    }

    /** @return array<string, string> column => URL sorting by it (toggles the direction of the current column) */
    private function sortUrls(int $id, array $filter): array
    {
        $urls = [];
        foreach (self::SORTS as $sort) {
            $dir = $filter['sort'] === $sort && $filter['dir'] === 'asc' ? 'desc' : 'asc';
            $urls[$sort] = $this->url(['id' => $id, 'sort' => $sort, 'dir' => $dir] + $this->active(array_diff_key($filter, ['sort' => 1, 'dir' => 1])));
        }
        return $urls;
    }

    /** @return array<string, array{label: string, url: string}> product type => new product of that type in the folder */
    private function newUrls(int $id, string $returnUrl): array
    {
        if (!$this->user()->check('tables_modify', self::TABLE)) {
            return [];
        }
        $urls = [];
        foreach ($this->types->all() as $type => $definition) {
            $urls[$type] = ['label' => $this->languageService()->sL($definition->getLabel()) ?: $type, 'url' => $this->recordUrl(['edit' => [self::TABLE => [$id => 'new']], 'defVals' => [self::TABLE => ['product_type' => $type]], 'returnUrl' => $returnUrl])];
        }
        return $urls;
    }

    /** The filter values that differ from the defaults (for URLs). */
    private function active(array $filter): array
    {
        return array_filter($filter, static fn($value, string $key) => !in_array($value, ['', 0], true) && !($key === 'sort' && $value === 'title') && !($key === 'dir' && $value === 'asc'), ARRAY_FILTER_USE_BOTH);
    }

    private function url(array $parameters): string
    {
        return (string)$this->uriBuilder->buildUriFromRoute(self::ROUTE, $parameters);
    }

    private function recordUrl(array $parameters): string
    {
        return (string)$this->uriBuilder->buildUriFromRoute('record_edit', $parameters);
    }

    private function label(string $key): string
    {
        return $this->languageService()->sL(self::LL . $key) ?: $key;
    }

    private function user(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }

    private function languageService(): LanguageService
    {
        return $GLOBALS['LANG'];
    }

    /**
     * Thumbnail URL, empty when there is no image or it cannot be processed. Processing runs with the editor's file
     * rights: without a file mount on the image's folder the core throws (InsufficientFolderAccessPermissionsException)
     * – that must cost the thumbnail, not the whole module.
     */
    private static function thumbnail(?\TYPO3\CMS\Core\Resource\FileReference $image): string
    {
        if ($image === null) {
            return '';
        }
        try {
            return (string)$image->getOriginalFile()
                ->process(\TYPO3\CMS\Core\Resource\ProcessedFile::CONTEXT_IMAGECROPSCALEMASK, ['width' => '48c', 'height' => '48c'])
                ->getPublicUrl();
        } catch (\TYPO3\CMS\Core\Resource\Exception $e) {
            return '';
        }
    }
}
