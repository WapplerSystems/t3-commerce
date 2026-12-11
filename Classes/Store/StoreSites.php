<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Store;

use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * The sites that are stores: a shop is configured there (commerce.storagePid or commerce.detailPid set). Used for
 * the store choices in the backend; if no site is configured yet, all sites are offered.
 */
final readonly class StoreSites
{
    public function __construct(private SiteFinder $siteFinder) {}

    /** @return list<Site> */
    public function all(): array
    {
        $sites = array_values($this->siteFinder->getAllSites());
        $stores = array_values(array_filter($sites, static fn(Site $site) => trim((string)$site->getSettings()->get('commerce.storagePid', '')) !== ''
            || (int)$site->getSettings()->get('commerce.detailPid', 0) > 0));
        return $stores !== [] ? $stores : $sites;
    }

    public static function title(Site $site): string
    {
        $title = trim((string)($site->getConfiguration()['websiteTitle'] ?? '')) ?: $site->getDefaultLanguage()->getWebsiteTitle();
        return $title !== '' ? $title : $site->getBase()->getHost() . rtrim($site->getBase()->getPath(), '/');
    }
}
