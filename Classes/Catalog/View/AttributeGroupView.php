<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Catalog\View;

final readonly class AttributeGroupView
{
    /** @param list<AttributeView> $attributes */
    public function __construct(public string $title, public array $attributes) {}
}
