<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ProductType;

/** Like simple, but no shipping and no weight (service, inspection, course). */
final class VirtualProductType extends AbstractProductType
{
    public function getIdentifier(): string
    {
        return 'virtual';
    }

    public function isShippable(): bool
    {
        return false;
    }
}
