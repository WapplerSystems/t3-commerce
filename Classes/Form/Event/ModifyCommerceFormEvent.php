<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Event;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Before a shop form is built: change the form definition array – add fields, validators or finishers, change labels
 * or rules. $formType: "checkout", "return", "productOptions". Values of added fields of the checkout are stored with the
 * order (additional fields) without further code.
 */
final class ModifyCommerceFormEvent
{
    /**
     * @param array<string, mixed> $configuration the form definition (EXT:form array)
     * @param array<string, mixed> $context runtime data (order, cart, product ...) – read only
     */
    public function __construct(
        public readonly string $formType,
        public array $configuration,
        public readonly array $context,
        public readonly ?ServerRequestInterface $request,
    ) {}
}
