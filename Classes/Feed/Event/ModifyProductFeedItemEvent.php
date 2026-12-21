<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Feed\Event;

use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use WapplerSystems\Commerce\Catalog\View\VariantView;

/**
 * One item of the product feed before it is written: change or add attributes (google_product_category,
 * custom_label_0, shipping, …) or drop the item (setItem(null)). Keys are the Google attribute names without "g:";
 * a list value (additional_image_link) is written as repeated elements.
 */
final class ModifyProductFeedItemEvent
{
    /** @param array<string, string|list<string>> $item */
    public function __construct(
        private ?array $item,
        /** the product row (overlaid, of the feed language) */
        public readonly array $product,
        /** the variant of a configurable product, null for other products */
        public readonly ?VariantView $variant,
        public readonly Site $site,
        public readonly SiteLanguage $language,
    ) {}

    /** @return array<string, string|list<string>>|null */
    public function getItem(): ?array
    {
        return $this->item;
    }

    /** @param array<string, string|list<string>>|null $item null = leave the product out of the feed */
    public function setItem(?array $item): void
    {
        $this->item = $item;
    }
}
