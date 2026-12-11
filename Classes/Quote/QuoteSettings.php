<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Quote;

use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Store\StoreSettings;

/** Quote requests of a site ("commerce.quotes.*"). */
final readonly class QuoteSettings
{
    public function __construct(
        /** every cart can be sent as a quote request (B2B); without it only carts with "price on request" lines */
        public bool $enabled,
        /** page with the quote request form (plugin "Quote request") */
        public int $pid,
    ) {}

    public static function fromSite(Site $site, ?int $languageId = null): self
    {
        $settings = StoreSettings::of($site, $languageId);
        return new self((bool)$settings->get('commerce.quotes.enabled', false), (int)$settings->get('commerce.quotes.pid', 0));
    }
}
