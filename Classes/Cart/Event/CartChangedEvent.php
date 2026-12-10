<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart\Event;

/** After lines were added, changed or removed (not after the automatic corrections while displaying the cart). */
final readonly class CartChangedEvent
{
    public function __construct(
        public int $cart,
        /** add | update | remove | merge */
        public string $action,
    ) {}
}
