<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tca;

use WapplerSystems\Commerce\Store\StoreSites;

/** itemsProcFunc: the stores (sites with a shop, StoreSites) as options of a "sites" field. */
final readonly class SiteItems
{
    public function __construct(private StoreSites $stores) {}

    public function addItems(array &$params): void
    {
        foreach ($this->stores->all() as $site) {
            $title = StoreSites::title($site);
            $params['items'][] = [
                'label' => ($title !== '' ? $title . ' ' : '') . '[' . $site->getIdentifier() . ']',
                'value' => $site->getIdentifier(),
                'icon' => 'apps-pagetree-folder-root',
            ];
        }
    }
}
