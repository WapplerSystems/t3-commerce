<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Store;

use TYPO3\CMS\Core\Context\AspectInterface;
use TYPO3\CMS\Core\Context\Exception\AspectPropertyNotFoundException;

/**
 * The store of the current request – Magento's "website": the TYPO3 site. Set by the StoreMiddleware in the
 * frontend and by the search indexer per site; everywhere else (backend, CLI) there is none and the scope is global.
 *
 * Context aspect "commerce.store", properties "site" (identifier, '' = none) and "languageId".
 */
final readonly class StoreAspect implements AspectInterface
{
    public const NAME = 'commerce.store';

    public function __construct(
        private string $site = '',
        private int $languageId = 0,
    ) {}

    public function get(string $name): string|int
    {
        return match ($name) {
            'site' => $this->site,
            'languageId' => $this->languageId,
            default => throw new AspectPropertyNotFoundException('Property "' . $name . '" not found in aspect "' . self::NAME . '".', 1765400001),
        };
    }
}
