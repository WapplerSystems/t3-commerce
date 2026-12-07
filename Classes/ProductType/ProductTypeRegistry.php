<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ProductType;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use WapplerSystems\Commerce\ProductType\Exception\UnknownProductTypeException;

/** All product types registered with the DI tag ws_commerce.product_type, keyed by identifier. */
final class ProductTypeRegistry
{
    /** @var array<string, ProductTypeInterface> */
    private array $types = [];

    /** @param iterable<ProductTypeInterface> $types */
    public function __construct(#[AutowireIterator(ProductTypeInterface::TAG)] iterable $types)
    {
        foreach ($types as $type) {
            $identifier = $type->getIdentifier();
            if (isset($this->types[$identifier])) {
                throw new \LogicException(sprintf('Product type "%s" is registered twice (%s, %s)', $identifier, $this->types[$identifier]::class, $type::class), 1765100033);
            }
            $this->types[$identifier] = $type;
        }
    }

    public function has(string $identifier): bool
    {
        return isset($this->types[$identifier]);
    }

    public function get(string $identifier): ProductTypeInterface
    {
        return $this->types[$identifier] ?? throw new UnknownProductTypeException(sprintf('Unknown product type "%s"', $identifier), 1765100034);
    }

    /** @return array<string, ProductTypeInterface> */
    public function all(): array
    {
        return $this->types;
    }
}
