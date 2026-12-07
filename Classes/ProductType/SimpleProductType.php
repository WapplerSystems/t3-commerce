<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ProductType;

/** Own price, stock and weight; may be a variant of a configurable product (parent). */
final class SimpleProductType extends AbstractProductType
{
    public function getIdentifier(): string
    {
        return 'simple';
    }
}
