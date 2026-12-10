<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search;

/** What a visitor searches for. */
final readonly class SearchQuery
{
    public const SORTS = ['relevance', 'price_asc', 'price_desc', 'title', 'newest', 'manual'];

    /**
     * @param list<int> $storagePids
     * @param list<int> $categories
     * @param array<string, list<string>> $filters facet field ("a_farbe") => selected values (OR inside, AND across)
     */
    public function __construct(
        public string $text = '',
        public array $storagePids = [],
        public array $categories = [],
        public array $filters = [],
        public bool $inStockOnly = false,
        public string $sort = 'relevance',
        public int $page = 1,
        public int $perPage = 12,
        /** categories chosen in the category facet (OR) – within the plugin's own categories */
        public array $categoryFilter = [],
        /** price range of the customer's price, decimal strings ('' = open) */
        public string $priceMin = '',
        public string $priceMax = '',
    ) {}

    public function hasFilters(): bool
    {
        return $this->filters !== [] || $this->categoryFilter !== [] || $this->priceMin !== '' || $this->priceMax !== '';
    }

    /** From plugin arguments; unknown keys and silly values are dropped. */
    public static function fromArguments(string $text, array $filters, string $sort, int $page, array $storagePids, array $categories, bool $inStockOnly, int $perPage, array $categoryFilter = [], string $priceMin = '', string $priceMax = ''): self
    {
        $price = static function (string $value): string {
            $value = str_replace([',', ' ', "'"], ['.', '', ''], trim($value));
            return is_numeric($value) && (float)$value >= 0 && (float)$value < 1e9 ? rtrim(rtrim(number_format((float)$value, 2, '.', ''), '0'), '.') : '';
        };
        [$priceMin, $priceMax] = [$price($priceMin), $price($priceMax)];
        if ($priceMin !== '' && $priceMax !== '' && (float)$priceMin > (float)$priceMax) {
            [$priceMin, $priceMax] = [$priceMax, $priceMin];
        }
        $clean = [];
        foreach ($filters as $field => $values) {
            if (!is_string($field) || !preg_match('/^a_[a-z0-9_]{1,60}$/', $field)) {
                continue;
            }
            $values = array_values(array_unique(array_filter(array_map(static fn($v) => is_scalar($v) ? mb_substr(trim((string)$v), 0, 100) : '', (array)$values), static fn($v) => $v !== '')));
            if ($values !== []) {
                $clean[$field] = array_slice($values, 0, 30);
            }
        }
        return new self(
            mb_substr(trim($text), 0, 200),
            $storagePids,
            $categories,
            array_slice($clean, 0, 20, true),
            $inStockOnly,
            in_array($sort, self::SORTS, true) ? $sort : ($text !== '' ? 'relevance' : 'manual'),
            max(1, min(500, $page)),
            max(1, min(100, $perPage)),
            array_slice(array_values(array_unique(array_filter(array_map('intval', array_filter($categoryFilter, 'is_scalar')), static fn(int $v) => $v > 0))), 0, 30),
            $priceMin,
            $priceMax,
        );
    }
}
