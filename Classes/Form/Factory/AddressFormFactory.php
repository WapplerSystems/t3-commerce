<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Factory;

use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Address of the address book. Context (AccountController): address (uid, 0 = new), values (field => value),
 * countries (code => name), redirect, flashQueue.
 */
#[Autoconfigure(public: true, shared: false)]
class AddressFormFactory extends AbstractCommerceFormFactory
{
    protected function getFormType(): string
    {
        return 'address';
    }

    protected function extend(array $configuration, array $context, ?ServerRequestInterface $request): array
    {
        $values = is_array($context['values'] ?? null) ? $context['values'] : [];
        $countries = is_array($context['countries'] ?? null) ? $context['countries'] : [];
        foreach ($values as $identifier => $value) {
            $configuration = self::changeElement($configuration, (string)$identifier, static function (array $element) use ($value): array {
                $element['defaultValue'] = $value;
                return $element;
            });
        }
        // state / province only where a country of the shop has them (USA, Canada)
        if (array_intersect(array_map('strval', array_keys($countries)), \WapplerSystems\Commerce\Address\Regions::countries()) === []) {
            $configuration = self::changeElement($configuration, 'region', static fn() => null);
        }
        return self::changeElement($configuration, 'country', static function (array $element) use ($countries): array {
            $element['properties']['options'] = $countries;
            return $element;
        });
    }
}
