<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ViewHelpers;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Payment\PaymentMethodRepository;
use WapplerSystems\Commerce\Payment\PaymentProviderRegistry;

/**
 * The payment methods the shop offers, for a footer, an info page or a product page: visible records of the site's
 * storage folders in the page's language, without those whose provider is missing or not usable here – PayPal or
 * Stripe without access data, a provider that does not take the shop currency. Country, customer group and order
 * total are not known outside the checkout, so their limits are ignored: the list says what the shop accepts at all.
 *
 *     <f:variable name="paymentMethods" value="{commerce:paymentMethods()}" />
 *     <f:for each="{paymentMethods}" as="method"><li>{method.title}</li></f:for>
 */
final class PaymentMethodsViewHelper extends AbstractViewHelper
{
    public function __construct(
        private readonly PaymentMethodRepository $paymentMethods,
        private readonly PaymentProviderRegistry $providers,
    ) {}

    /** @return list<array{uid: int, title: string, description: string, provider: string}> */
    public function render(): array
    {
        $request = $this->renderingContext->hasAttribute(ServerRequestInterface::class)
            ? $this->renderingContext->getAttribute(ServerRequestInterface::class)
            : null;
        return $request instanceof ServerRequestInterface ? $this->forRequest($request) : [];
    }

    /** @return list<array{uid: int, title: string, description: string, provider: string}> */
    public function forRequest(ServerRequestInterface $request): array
    {
        $site = $request->getAttribute('site');
        if (!$site instanceof Site) {
            return [];
        }
        $language = $request->getAttribute('language');
        $settings = CheckoutSettings::fromSite($site, $language instanceof SiteLanguage ? $language->getLanguageId() : null);
        $methods = [];
        foreach ($this->paymentMethods->findListed($settings->storagePids) as $row) {
            $provider = (string)$row['provider'];
            if (!$this->providers->has($provider) || !$this->providers->get($provider)->isAvailable($settings->currency)) {
                continue;
            }
            $methods[] = [
                'uid' => (int)$row['uid'],
                'title' => (string)$row['title'],
                'description' => (string)($row['description'] ?? ''),
                'provider' => $provider,
            ];
        }
        return $methods;
    }
}
