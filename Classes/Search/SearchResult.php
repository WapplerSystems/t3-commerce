<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search;

/** Product uids of a result page with total and facets. */
final readonly class SearchResult
{
    /**
     * @param list<int> $uids in result order
     * @param list<array{field: string, label: string, values: list<array{value: string, count: int, selected: bool}>}> $facets
     */
    public function __construct(
        public array $uids,
        public int $total,
        public int $page,
        public int $pages,
        public array $facets = [],
        public bool $fromIndex = true,
    ) {}
}
