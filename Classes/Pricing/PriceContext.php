<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing;

use TYPO3\CMS\Core\Context\Context;
use WapplerSystems\Commerce\Store\StoreScope;

/** Who buys how many when and where (store = site identifier, '' = global): everything a price depends on besides the product. */
final readonly class PriceContext
{
    /** @var list<int> */
    public array $customerGroups;

    public string $quantity;

    /** @param list<int> $customerGroups fe_groups uids of the customer; empty = not logged in */
    public function __construct(
        array $customerGroups = [],
        string|int $quantity = '1',
        public ?\DateTimeImmutable $date = null,
        public string $site = '',
    ) {
        $this->customerGroups = array_values(array_unique(array_filter(array_map(intval(...), $customerGroups), static fn(int $g) => $g > 0)));
        $quantity = (string)$quantity;
        if (!is_numeric($quantity) || bccomp($quantity, '0', Amount::SCALE) <= 0) {
            throw new \InvalidArgumentException(sprintf('Quantity must be > 0, got "%s"', $quantity), 1765100021);
        }
        $this->quantity = $quantity;
    }

    /** Groups of the logged-in frontend user (TYPO3 adds the pseudo groups 0 and -2, which are dropped). */
    public static function fromContext(Context $context, string|int $quantity = '1'): self
    {
        $groups = $context->getPropertyFromAspect('frontend.user', 'isLoggedIn', false)
            ? (array)$context->getPropertyFromAspect('frontend.user', 'groupIds', [])
            : [];
        return new self($groups, $quantity, $context->getPropertyFromAspect('date', 'full'), StoreScope::site($context));
    }

    public function withQuantity(string|int $quantity): self
    {
        return new self($this->customerGroups, $quantity, $this->date, $this->site);
    }
}
