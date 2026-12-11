<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Withdrawal;

use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Store\StoreSettings;

/** Withdrawal function of a site ("commerce.withdrawal.*"). */
final readonly class WithdrawalSettings
{
    public function __construct(
        public bool $enabled,
        /** withdrawal period in days, counted from shipping (or the order for goods without shipping) */
        public int $days,
        /** page with the withdrawal form (plugin "Withdrawal") */
        public int $pid,
    ) {}

    public static function fromSite(Site $site, ?int $languageId = null): self
    {
        $settings = StoreSettings::of($site, $languageId);
        return new self(
            (bool)$settings->get('commerce.withdrawal.enabled', false),
            max(0, (int)$settings->get('commerce.withdrawal.days', 14)),
            (int)$settings->get('commerce.withdrawal.pid', 0),
        );
    }
}
