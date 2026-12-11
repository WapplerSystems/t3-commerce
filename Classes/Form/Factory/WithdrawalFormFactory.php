<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Factory;

use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Withdrawal form. Context (WithdrawalController): name, email, orderNumber (defaults from the account link and the
 * logged-in customer), loggedIn, redirect, flashQueue. Deliberately no minimum fill-in time (it needs JavaScript) and
 * no content filter: a withdrawal must never be refused for the visitor's browser or wording – the form's honeypot is
 * the only spam protection.
 */
#[Autoconfigure(public: true, shared: false)]
class WithdrawalFormFactory extends AbstractCommerceFormFactory
{
    protected function getFormType(): string
    {
        return 'withdrawal';
    }

    protected function extend(array $configuration, array $context, ?ServerRequestInterface $request): array
    {
        foreach (['name' => 'name', 'email' => 'email', 'order_number' => 'orderNumber'] as $field => $key) {
            $value = (string)($context[$key] ?? '');
            if ($value !== '') {
                $configuration = self::changeElement($configuration, $field, static function (array $element) use ($value) {
                    $element['defaultValue'] = $value;
                    return $element;
                });
            }
        }
        return $configuration;
    }
}
