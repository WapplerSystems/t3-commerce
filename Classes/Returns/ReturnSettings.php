<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Returns;

use TYPO3\CMS\Core\Site\Entity\Site;

/** Site settings commerce.returns.*: return requests from the customer account. */
final readonly class ReturnSettings
{
    /** @param list<string> $reasons */
    public function __construct(
        public bool $enabled,
        public int $days,
        public array $reasons,
    ) {}

    /** @param int|null $languageId language (store view) whose overrides apply; null = of the current store */
    public static function fromSite(Site $site, ?int $languageId = null): self
    {
        $settings = \WapplerSystems\Commerce\Store\StoreSettings::of($site, $languageId);
        $reasons = array_values(array_filter(array_map('trim', explode(',', (string)$settings->get('commerce.returns.reasons', 'damaged,wrong_item,not_as_described,no_longer_needed,other')))));
        return new self(
            (bool)$settings->get('commerce.returns.enabled', false),
            max(0, (int)$settings->get('commerce.returns.days', 14)),
            $reasons !== [] ? $reasons : ['other'],
        );
    }
}
