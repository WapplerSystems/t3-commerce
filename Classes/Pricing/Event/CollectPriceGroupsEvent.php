<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing\Event;

/**
 * Customer groups that get their own rows in the price index and the search index. ws_commerce finds the groups of
 * tier prices and catalog rules itself; a listener of ModifyCalculatedPriceEvent that prices by group (ERP prices,
 * partner conditions) adds its groups here, otherwise listings and filters show those customers the guest price.
 */
final class CollectPriceGroupsEvent
{
    /** @param list<int> $groups */
    public function __construct(private array $groups) {}

    /** @return list<int> */
    public function getGroups(): array
    {
        return $this->groups;
    }

    public function addGroup(int $group): void
    {
        if ($group > 0 && !in_array($group, $this->groups, true)) {
            $this->groups[] = $group;
        }
    }
}
