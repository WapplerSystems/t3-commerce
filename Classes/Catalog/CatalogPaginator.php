<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Catalog;

use TYPO3\CMS\Core\Pagination\AbstractPaginator;

/** Paginates a CatalogQuery with LIMIT/OFFSET in SQL – only the rows of the current page are loaded. */
final class CatalogPaginator extends AbstractPaginator
{
    /** @var list<array<string, mixed>> */
    private array $items = [];
    private ?int $total = null;

    public function __construct(
        private readonly CatalogRepository $repository,
        private readonly CatalogQuery $query,
        int $currentPageNumber = 1,
        int $itemsPerPage = 12,
    ) {
        $this->setCurrentPageNumber($currentPageNumber);
        $this->setItemsPerPage($itemsPerPage);
        $this->updateInternalState();
    }

    /** @return list<array<string, mixed>> */
    public function getPaginatedItems(): iterable
    {
        return $this->items;
    }

    protected function updatePaginatedItems(int $itemsPerPage, int $offset): void
    {
        $this->items = $this->getTotalAmountOfItems() === 0 ? [] : $this->repository->find($this->query, $itemsPerPage, $offset);
    }

    protected function getTotalAmountOfItems(): int
    {
        return $this->total ??= $this->repository->count($this->query);
    }

    protected function getAmountOfItemsOnCurrentPage(): int
    {
        return count($this->items);
    }
}
