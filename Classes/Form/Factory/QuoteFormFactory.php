<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Factory;

use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Quote request form. Context (QuoteController): company, name, email, phone (logged-in customer), loggedIn,
 * redirect, flashQueue. Guests get the fork's spam protection for the comment.
 */
#[Autoconfigure(public: true, shared: false)]
class QuoteFormFactory extends AbstractCommerceFormFactory
{
    protected function getFormType(): string
    {
        return 'quote';
    }

    protected function extend(array $configuration, array $context, ?ServerRequestInterface $request): array
    {
        foreach (['company', 'name', 'email', 'phone'] as $field) {
            $value = (string)($context[$field] ?? '');
            if ($value !== '') {
                $configuration = self::changeElement($configuration, $field, static function (array $element) use ($value) {
                    $element['defaultValue'] = $value;
                    return $element;
                });
            }
        }
        if (!($context['loggedIn'] ?? false)) {
            $configuration['validators'] = [
                ...($configuration['validators'] ?? []),
                ['identifier' => 'EntropySpam', 'options' => ['textFieldIdentifiers' => ['comment']]],
            ];
        }
        return $configuration;
    }
}
