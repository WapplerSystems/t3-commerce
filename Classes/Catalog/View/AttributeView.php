<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Catalog\View;

/** One attribute value, ready for output: "text" is formatted for the site language (number format, date, yes/no). */
final readonly class AttributeView
{
    /** @param list<OptionView> $options chosen options of select/multiselect attributes */
    public function __construct(
        public int $uid,
        public string $code,
        public string $label,
        public string $unit,
        public string $input,
        public string $text,
        public array $options = [],
    ) {}
}
