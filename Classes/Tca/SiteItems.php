<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tca;

use TYPO3\CMS\Core\Site\SiteFinder;

/** itemsProcFunc: all sites (stores) as options of a "sites" field (identifier as value, website title or base as label). */
final readonly class SiteItems
{
    public function __construct(private SiteFinder $siteFinder) {}

    public function addItems(array &$params): void
    {
        foreach ($this->siteFinder->getAllSites() as $site) {
            $title = trim((string)($site->getConfiguration()['websiteTitle'] ?? '')) ?: $site->getDefaultLanguage()->getWebsiteTitle();
            if ($title === '') {
                $title = $site->getBase()->getHost() . rtrim($site->getBase()->getPath(), '/');
            }
            $params['items'][] = [
                'label' => ($title !== '' ? $title . ' ' : '') . '[' . $site->getIdentifier() . ']',
                'value' => $site->getIdentifier(),
                'icon' => 'apps-pagetree-folder-root',
            ];
        }
    }
}
