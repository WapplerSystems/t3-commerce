<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Factory;

use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Product review. Context (ReviewFormController): product, pid, loggedIn, author (name of the logged-in customer),
 * verified, moderation, redirect, flashQueue. Logged-in customers review under their name (no "author" field);
 * guests get the fork's spam protection (entropy filter, minimum fill-in time).
 */
#[Autoconfigure(public: true, shared: false)]
class ReviewFormFactory extends AbstractCommerceFormFactory
{
    protected function getFormType(): string
    {
        return 'review';
    }

    protected function extend(array $configuration, array $context, ?ServerRequestInterface $request): array
    {
        if ($context['loggedIn'] ?? false) {
            return self::changeElement($configuration, 'author', static fn() => null);
        }
        $configuration['validators'] = [
            ...($configuration['validators'] ?? []),
            ['identifier' => 'EntropySpam', 'options' => ['textFieldIdentifiers' => ['title', 'text']]],
            ['identifier' => 'MinimumFillTime', 'options' => ['minimumSeconds' => 3]],
        ];
        return $configuration;
    }
}
