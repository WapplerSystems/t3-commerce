<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Checkout;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use WapplerSystems\Commerce\Checkout\Event\CollectLockedCheckoutValuesEvent;

/** The checkout values listeners lock for this request (CollectLockedCheckoutValuesEvent). */
final readonly class LockedCheckoutValues
{
    public function __construct(private EventDispatcherInterface $eventDispatcher) {}

    /** @return array<string, string> identifier => value */
    public function forRequest(ServerRequestInterface $request): array
    {
        return $this->eventDispatcher->dispatch(new CollectLockedCheckoutValuesEvent($request, CheckoutSubmission::feUser($request)))->getValues();
    }

    /**
     * Submitted values with the locked ones put over them.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function apply(array $values, ServerRequestInterface $request): array
    {
        return $this->forRequest($request) + $values;
    }

    /** Checkout data with the locked values put over it (prefill, stored entries). */
    public function applyToData(CheckoutData $data, ServerRequestInterface $request): CheckoutData
    {
        $locked = $this->forRequest($request);
        if ($locked === []) {
            return $data;
        }
        $array = $data->toArray();
        foreach ($locked as $identifier => $value) {
            [$prefix, $field] = array_pad(explode('_', $identifier, 2), 2, '');
            if (in_array($prefix, ['billing', 'shipping'], true) && in_array($field, CheckoutData::ADDRESS_FIELDS, true)) {
                $array[$prefix][$field] = $value;
            } elseif (array_key_exists($identifier, $array) && !is_array($array[$identifier])) {
                $array[$identifier] = $value;
            }
        }
        return CheckoutData::fromArray($array);
    }
}
