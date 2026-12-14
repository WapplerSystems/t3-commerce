<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\Form\Factory\AbstractCommerceFormFactory;
use WapplerSystems\Commerce\Form\Factory\ProductOptionsFormFactory;
use WapplerSystems\Commerce\Pricing\PriceContext;

/**
 * Add-to-cart block of a product with custom options, as EXT:form form (ProductOptions.form.yaml). Rendered not
 * cached inside the cached detail page (lib.commerceProductOptions, data "product" = uid): EXT:form validates on the
 * product page itself and shows errors at the fields; the rest of the page stays cached.
 */
final class ProductOptionsController extends ActionController
{
    public function __construct(
        private readonly CatalogRepository $catalog,
        private readonly ProductViewFactory $views,
        private readonly Context $context,
    ) {}

    public function formAction(): ResponseInterface
    {
        $uid = (int)($this->request->getAttribute('currentContentObject')?->data['product'] ?? 0);
        $row = $uid > 0 ? $this->catalog->findByUid($uid) : null;
        $cartPid = (int)($this->settings['cartPid'] ?? 0);
        if ($row === null || $cartPid <= 0) {
            return $this->htmlResponse('');
        }
        $language = $this->request->getAttribute('language');
        $detail = $this->views->detail($row, PriceContext::fromContext($this->context), $language);
        if (!$detail->purchasable) {
            return $this->htmlResponse('');
        }
        $currency = (string)($this->settings['currency'] ?? '') ?: 'EUR';
        $surcharge = fn(array $row): string => $this->surcharge($row, $currency, $language);
        $variants = [];
        foreach ($detail->variants as $variant) {
            if ($variant->inStock) {
                $variants[(string)$variant->uid] = $variant->label . ($variant->price !== null ? ' – ' . $this->money((string)$variant->price->price, $currency, $language) : '');
            }
        }
        $options = array_map(static function (array $option) use ($surcharge): array {
            $option['surcharge'] = $surcharge($option);
            $option['values'] = array_map(static fn(array $value) => $value + ['surcharge' => $surcharge($value)], $option['values'] ?? []);
            return $option;
        }, $detail->customOptions);
        $links = array_map(static fn(array $link) => [
            'uid' => (int)$link['uid'], 'title' => (string)$link['title'], 'optional' => (bool)$link['optional'], 'surcharge' => $surcharge($link),
        ], $detail->downloadLinks);

        $site = $this->request->getAttribute('site');
        $this->view->assignMultiple([
            'productForm' => [
                'persistenceIdentifier' => (string)\WapplerSystems\Commerce\Store\StoreSettings::of($site)->get('commerce.forms.productOptions', 'EXT:ws_commerce/Resources/Private/Forms/ProductOptions.form.yaml'),
                'factory' => ProductOptionsFormFactory::class,
                'override' => [
                    AbstractCommerceFormFactory::CONTEXT => [
                        'product' => (int)$row['uid'],
                        'variants' => $variants,
                        'downloadLinks' => $links,
                        'customOptions' => $options,
                        'quantityLimits' => $detail->quantityLimits + ['hint' => $detail->quantityLimits['min'] > 1 || $detail->quantityLimits['step'] > 1 || $detail->quantityLimits['max'] > 0
                            ? (\TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate('detail.quantityLimits', 'WsCommerce', [$detail->quantityLimits['min'], $detail->quantityLimits['max'] ?: '–', $detail->quantityLimits['step']]) ?? '')
                            : ''],
                        'cartUrl' => $this->uriBuilder->reset()->setCreateAbsoluteUri(true)->setTargetPageUid($cartPid)->build(),
                        'redirect' => (string)$this->request->getAttribute('normalizedParams')?->getRequestUrl(),
                        'flashQueue' => $this->getFlashMessageQueue()->getIdentifier(),
                    ],
                ],
            ],
        ]);
        return $this->htmlResponse();
    }

    /** "(+ 4,00 CHF)" / "(+ 10 %)" or "" */
    private function surcharge(array $row, string $currency, SiteLanguage $language): string
    {
        if ((float)($row['price'] ?? 0) <= 0) {
            return '';
        }
        $amount = ($row['price_type'] ?? '') === 'percent'
            ? rtrim(rtrim(number_format((float)$row['price'], 2, ',', ''), '0'), ',') . ' %'
            : $this->money((string)$row['price'], $currency, $language);
        return '(+ ' . $amount . ')';
    }

    private function money(string $amount, string $currency, SiteLanguage $language): string
    {
        $formatted = (new \NumberFormatter((string)$language->getLocale(), \NumberFormatter::CURRENCY))->formatCurrency((float)$amount, $currency);
        return $formatted === false ? $amount . ' ' . $currency : $formatted;
    }
}
