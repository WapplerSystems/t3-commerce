<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Form\Factory\AbstractCommerceFormFactory;
use WapplerSystems\Commerce\Form\Factory\QuoteFormFactory;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Quote\QuoteService;
use WapplerSystems\Commerce\Store\StoreSettings;

/** Plugin "Quote request": the cart lines and the contact form; sending empties the cart. Never cached. */
final class QuoteController extends ActionController
{
    public function __construct(
        private readonly CartService $cart,
        private readonly QuoteService $quotes,
        private readonly Context $context,
    ) {}

    public function formAction(): ResponseInterface
    {
        $site = $this->request->getAttribute('site');
        $cart = $this->cart->build(PriceContext::fromContext($this->context), $this->request->getAttribute('language'), false);
        $user = $this->request->getAttribute('frontend.user');
        $row = $user instanceof FrontendUserAuthentication && is_array($user->user) ? $user->user : [];
        $allowed = $this->quotes->allowed($cart, $site);
        $this->view->assignMultiple([
            'cart' => $cart,
            'currency' => CheckoutSettings::fromSite($site)->currency,
            'allowed' => $allowed,
            'settings' => $this->settings,
            'quoteForm' => !$allowed ? null : [
                'persistenceIdentifier' => (string)StoreSettings::of($site)->get('commerce.forms.quote', 'EXT:ws_commerce/Resources/Private/Forms/Quote.form.yaml'),
                'factory' => QuoteFormFactory::class,
                'override' => [
                    AbstractCommerceFormFactory::CONTEXT => [
                        'company' => (string)($row['company'] ?? ''),
                        'name' => trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? '')) ?: (string)($row['name'] ?? ''),
                        'email' => (string)($row['email'] ?? ''),
                        'phone' => (string)($row['telephone'] ?? ''),
                        'loggedIn' => $row !== [],
                        'redirect' => (string)$this->uriBuilder->reset()->setCreateAbsoluteUri(true)->build(),
                        'flashQueue' => $this->getFlashMessageQueue()->getIdentifier(),
                    ],
                ],
            ],
        ]);
        return $this->htmlResponse()->withHeader('Cache-Control', 'private, no-store');
    }
}
