<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Product;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspect;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Custom options of a product with their values, default language with the titles of the current language laid
 * over (mixed: an untranslated option still shows its default title). Prices are l10n_mode=exclude.
 */
final class CustomOptionRepository
{
    public const OPTION_TABLE = 'tx_wscommerce_domain_model_customoption';
    public const VALUE_TABLE = 'tx_wscommerce_domain_model_customoptionvalue';

    /** @var array<string, list<array<string, mixed>>> */
    private array $cache = [];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly Context $context,
    ) {}

    /**
     * @return list<array<string, mixed>> option rows in sorting order, each with "values" (list of value rows)
     */
    public function findForProduct(int $product): array
    {
        $language = (int)$this->context->getPropertyFromAspect('language', 'contentId', 0);
        $key = $product . ':' . $language;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $options = $this->load(self::OPTION_TABLE, 'product', [$product]);
        $values = $options === [] ? [] : $this->load(self::VALUE_TABLE, 'custom_option', array_map(static fn(array $o) => (int)$o['uid'], $options));
        foreach ($options as &$option) {
            $option['values'] = array_values(array_filter($values, static fn(array $v) => (int)$v['custom_option'] === (int)$option['uid']));
        }
        return $this->cache[$key] = $options;
    }

    /**
     * @param list<int> $parents
     * @return list<array<string, mixed>>
     */
    private function load(string $table, string $parentField, array $parents): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $qb->select('*')->from($table)
            ->where(
                $qb->expr()->in($parentField, $qb->createNamedParameter($parents, Connection::PARAM_INT_ARRAY)),
                $qb->expr()->in('sys_language_uid', [0, -1]),
            )
            ->orderBy('sorting')
            ->executeQuery()
            ->fetchAllAssociative();
        $language = $this->context->getAspect('language');
        if (!$language instanceof LanguageAspect || $language->getContentId() === 0) {
            return $rows;
        }
        $mixed = new LanguageAspect($language->getId(), $language->getContentId(), LanguageAspect::OVERLAYS_MIXED, $language->getFallbackChain());
        $pageRepository = GeneralUtility::makeInstance(PageRepository::class, $this->context);
        // the overlay brings the translated texts; uid and the parent field stay those of the default record – a
        // translated value points to the translated option, and matching it to its option would fail otherwise
        return array_map(
            static fn(array $row) => array_replace($row, $pageRepository->getLanguageOverlay($table, $row, $mixed) ?? [], ['uid' => $row['uid'], $parentField => $row[$parentField]]),
            $rows
        );
    }
}
