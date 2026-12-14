<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Seo;

use TYPO3\CMS\Core\Resource\FileReference;
use WapplerSystems\Commerce\Catalog\View\ProductDetail;
use WapplerSystems\Commerce\Pricing\Amount;

/**
 * schema.org Product with Offer / AggregateOffer for the detail page (rich results). Prices are what a guest sees
 * (the page is cached per customer group anyway). Description and brand come from the attributes "short_description"
 * or "description" and "brand" or "manufacturer", if the product has them.
 */
final class ProductStructuredData
{
    private const DESCRIPTION_CODES = ['short_description', 'description'];
    private const BRAND_CODES = ['brand', 'manufacturer'];

    /** @return array<string, mixed> */
    /** @param list<array<string, mixed>> $reviews approved reviews (newest first) for "review" */
    public function build(ProductDetail $detail, string $url, string $currency, string $baseUrl, array $reviews = []): array
    {
        $card = $detail->product;
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $card->title,
            'url' => $url,
        ];
        if ($card->sku !== '') {
            $data['sku'] = $card->sku;
        }
        $images = array_values(array_filter(array_map(
            static fn(FileReference $image) => self::absolute((string)$image->getPublicUrl(), $baseUrl),
            $detail->images
        )));
        if ($images !== []) {
            $data['image'] = $images;
        }
        // the product's own text fields first, attributes with these codes for older catalogs
        $description = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($card->shortDescription ?: $card->description), ENT_QUOTES | ENT_HTML5)));
        if ($description === '') {
            $description = $this->attribute($detail, self::DESCRIPTION_CODES);
        }
        if ($description !== '') {
            $data['description'] = mb_substr($description, 0, 5000);
        }
        if (($brand = $this->attribute($detail, self::BRAND_CODES)) !== '') {
            $data['brand'] = ['@type' => 'Brand', 'name' => $brand];
        }

        $priced = array_values(array_filter($detail->variants, static fn($variant) => $variant->price !== null));
        if ($priced !== []) {
            $prices = array_map(static fn($variant) => $variant->price->amount, $priced);
            usort($prices, static fn(Amount $a, Amount $b) => $a->compare($b));
            $data['offers'] = [
                '@type' => 'AggregateOffer',
                'priceCurrency' => $currency,
                'lowPrice' => $prices[0]->toDecimalString(2),
                'highPrice' => end($prices)->toDecimalString(2),
                'offerCount' => count($priced),
                'availability' => self::availability(array_filter($priced, static fn($variant) => $variant->inStock) !== []),
            ];
        } elseif ($card->price !== null && !$card->price->isFrom) {
            $data['offers'] = [
                '@type' => 'Offer',
                'url' => $url,
                'priceCurrency' => $currency,
                'price' => $card->price->amount->toDecimalString(2),
                'availability' => self::availability(!$card->tracksStock || $card->inStock),
                'itemCondition' => 'https://schema.org/NewCondition',
            ];
        } elseif ($card->price !== null) {
            // grouped: "from" price of the parts
            $data['offers'] = [
                '@type' => 'AggregateOffer',
                'priceCurrency' => $currency,
                'lowPrice' => $card->price->amount->toDecimalString(2),
                'availability' => self::availability($card->inStock),
            ];
        }
        // approved reviews: the stars in search results
        if ($card->ratingCount > 0) {
            $data['aggregateRating'] = [
                '@type' => 'AggregateRating',
                'ratingValue' => number_format($card->ratingAverage, 1, '.', ''),
                'reviewCount' => $card->ratingCount,
                'bestRating' => 5,
                'worstRating' => 1,
            ];
            $data['review'] = array_map(static fn(array $review) => array_filter([
                '@type' => 'Review',
                'author' => ['@type' => 'Person', 'name' => (string)$review['author']],
                'datePublished' => date('Y-m-d', (int)$review['crdate']),
                'name' => (string)$review['title'],
                'reviewBody' => mb_substr((string)$review['text'], 0, 2000),
                'reviewRating' => ['@type' => 'Rating', 'ratingValue' => (int)$review['rating'], 'bestRating' => 5, 'worstRating' => 1],
            ], static fn($v) => $v !== ''), array_slice($reviews, 0, 5));
        }
        return $data;
    }

    /** As a script tag; JSON_HEX_TAG keeps "</script>" in a title from ending the tag. */
    public function scriptTag(array $data): string
    {
        return '<script type="application/ld+json">'
            . json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . '</script>';
    }

    /** @param list<string> $codes */
    private function attribute(ProductDetail $detail, array $codes): string
    {
        foreach ($codes as $code) {
            foreach ($detail->groups as $group) {
                foreach ($group->attributes as $attribute) {
                    if ($attribute->code === $code && trim($attribute->text) !== '') {
                        return trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($attribute->text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                    }
                }
            }
        }
        return '';
    }

    private static function availability(bool $inStock): string
    {
        return $inStock ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock';
    }

    private static function absolute(string $url, string $baseUrl): string
    {
        if ($url === '' || preg_match('#^https?://#', $url)) {
            return $url;
        }
        $parts = parse_url($baseUrl);
        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '') . '/' . ltrim($url, '/');
    }
}
