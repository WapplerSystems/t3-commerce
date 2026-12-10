<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Catalog\View;

final readonly class OptionView
{
    public function __construct(
        public int $uid,
        public string $label,
        /** CSS color (#rrggbb) or null */
        public ?string $swatch = null,
    ) {}
}
