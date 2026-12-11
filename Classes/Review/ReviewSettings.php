<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Review;

use TYPO3\CMS\Core\Site\Entity\Site;

/** Site settings commerce.reviews.*: who may review, moderation, notification. */
final readonly class ReviewSettings
{
    public const WHO = ['buyers', 'customers', 'everyone'];

    public function __construct(
        public bool $enabled,
        /** buyers: customers who bought the product; customers: any logged-in customer; everyone: also guests */
        public string $who,
        /** new reviews stay hidden until approved in the backend */
        public bool $moderation,
        /** mail to the shop address for every new review */
        public bool $notify,
    ) {}

    /** @param int|null $languageId language (store view) whose overrides apply; null = of the current store */
    public static function fromSite(Site $site, ?int $languageId = null): self
    {
        $settings = \WapplerSystems\Commerce\Store\StoreSettings::of($site, $languageId);
        $who = (string)$settings->get('commerce.reviews.who', 'buyers');
        return new self(
            (bool)$settings->get('commerce.reviews.enabled', false),
            in_array($who, self::WHO, true) ? $who : 'buyers',
            (bool)$settings->get('commerce.reviews.moderation', true),
            (bool)$settings->get('commerce.reviews.notify', true),
        );
    }
}
