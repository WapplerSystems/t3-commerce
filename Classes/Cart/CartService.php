<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart;

use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use WapplerSystems\Commerce\Cart\Event\CartChangedEvent;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Cart\View\CartLineView;
use WapplerSystems\Commerce\Cart\View\CartView;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\ProductType\Exception\NotPriceableException;
use WapplerSystems\Commerce\ProductType\Exception\SelectionRequiredException;
use WapplerSystems\Commerce\ProductType\ProductTypeRegistry;

/**
 * Cart operations of the current visitor (CartSession). What may be bought is decided here:
 *
 * - simple / virtual / downloadable: the product itself
 * - configurable: the chosen variant (must be a visible child), custom options of the parent
 * - grouped: every part with a quantity > 0 becomes its own line, all or nothing
 * - bundle: not yet (stage 2)
 *
 * Quantities are whole pieces, 1–9999. Products with own stock cannot be added beyond it unless backorders are allowed;
 * several lines of the same product (other options) share the stock. Prices are calculated on every build():
 * tier prices with the line quantity, customer group, special price, plus custom option surcharges.
 *
 * build() also repairs the cart and says so: lines of products that are gone, hidden or out of stock are removed,
 * quantities above the stock reduced. Messages go to the cart's notices and are shown once.
 */
final class CartService
{
    public const MAX_QUANTITY = 9999;

    public function __construct(
        private readonly CartSession $session,
        private readonly CartRepository $repository,
        private readonly CatalogRepository $catalog,
        private readonly ProductTypeRegistry $types,
        private readonly CustomOptionResolver $customOptions,
        private readonly DownloadableLinkResolver $downloadLinks,
        private readonly ProductViewFactory $views,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly HashService $hashService,
    ) {}

    /**
     * @param array<int|string, mixed> $parts grouped: part uid => quantity
     * @param array<int|string, mixed> $options custom options: option uid => value
     * @param array<int|string, mixed> $links downloadable: ticked optional download links
     * @throws CartException nothing is added
     */
    public function add(int $product, int $quantity = 1, int $variant = 0, array $parts = [], array $options = [], array $links = []): void
    {
        $row = $this->catalog->findByUid($product) ?? throw new CartException('product_unavailable');
        $type = (string)$row['product_type'];

        // what to add: list of [bought row, parent uid, quantity, normalized options, title]
        $lines = match (true) {
            $type === 'grouped' => $this->groupedLines($row, $parts),
            $type === 'configurable' => [$this->configurableLine($row, $variant, $quantity, $options)],
            $this->types->has($type) && $this->types->get($type)->isDirectlyPurchasable()
                => [[$row, 0, $this->quantity($quantity), $this->withLinks((int)$row['uid'], $this->customOptions->normalize((int)$row['uid'], $options), $links), (string)$row['title']]],
            default => throw new CartException('not_purchasable', [(string)$row['title']]),
        };

        $cart = $this->session->getOrCreateCart();
        $cartUid = (int)$cart['uid'];
        $inCart = $this->quantitiesByProduct($cartUid);
        foreach ($lines as [$bought, $parentUid, $qty, , $title]) {
            $stock = $this->stock($bought);
            $already = $inCart[(int)$bought['uid']] ?? 0;
            // more than the product allows per order: refused here, min and steps are adjusted in build()
            $limits = SaleQuantity::limits($bought, $parentUid > 0 ? $this->catalog->findByUid($parentUid) : null);
            if ($limits['max'] > 0 && $already + $qty > $limits['max']) {
                throw new CartException('quantity_max', [$title, $limits['max']]);
            }
            if ($stock !== null && $already + $qty > $stock) {
                throw new CartException('stock_insufficient', [$title, max(0, $stock - $already)]);
            }
            $inCart[(int)$bought['uid']] = $already + $qty;
        }
        foreach ($lines as [$bought, $parent, $qty, $normalized, $title]) {
            $this->repository->addOrIncrease($cartUid, (int)$bought['uid'], $parent, $qty, $normalized, $title);
            $this->repository->addNotice($cartUid, 'ok', 'added', [$title]);
        }
        $this->repository->touch($cartUid);
        $this->session->changed();
        $this->eventDispatcher->dispatch(new CartChangedEvent($cartUid, 'add'));
    }

    /**
     * New quantities; 0 removes the line. Quantities above the stock are reduced (with a notice in build()).
     *
     * @param array<int|string, mixed> $quantities line uid => quantity
     */
    public function update(array $quantities): void
    {
        $cart = $this->session->getCart();
        if ($cart === null) {
            return;
        }
        $cartUid = (int)$cart['uid'];
        foreach ($quantities as $item => $quantity) {
            if (!is_numeric($quantity) || $this->repository->findItem($cartUid, (int)$item) === null) {
                continue;
            }
            $quantity = (int)$quantity;
            if ($quantity <= 0) {
                $this->repository->removeItem($cartUid, (int)$item);
            } else {
                $this->repository->setQuantity($cartUid, (int)$item, min($quantity, self::MAX_QUANTITY));
            }
        }
        $this->repository->addNotice($cartUid, 'ok', 'updated');
        $this->repository->touch($cartUid);
        $this->session->changed();
        $this->eventDispatcher->dispatch(new CartChangedEvent($cartUid, 'update'));
    }

    public function remove(int $item): void
    {
        $cart = $this->session->getCart();
        $line = $cart === null ? null : $this->repository->findItem((int)$cart['uid'], $item);
        if ($line === null) {
            return;
        }
        $this->repository->removeItem((int)$cart['uid'], $item);
        $this->repository->addNotice((int)$cart['uid'], 'ok', 'removed', [(string)$line['title']]);
        $this->repository->touch((int)$cart['uid']);
        $this->session->changed();
        $this->eventDispatcher->dispatch(new CartChangedEvent((int)$cart['uid'], 'remove'));
    }

    /**
     * A message for the next display of the cart page – also for a visitor without cart yet.
     *
     * @param 'ok'|'warning'|'error' $type
     * @param list<string|int> $arguments
     */
    public function addNotice(string $type, string $key, array $arguments = []): void
    {
        $cart = $this->session->getOrCreateCart();
        $this->repository->addNotice((int)$cart['uid'], $type, $key, $arguments);
        $this->session->changed();
    }

    /** Number of pieces in the cart, without building it (mini cart). */
    public function countItems(): int
    {
        $cart = $this->session->getCart();
        return $cart === null ? 0 : array_sum($this->quantitiesByProduct((int)$cart['uid']));
    }

    /** $takeNotices = false: background refresh of another window, the notices stay for the cart page */
    public function build(PriceContext $priceContext, SiteLanguage $language, bool $takeNotices = true): CartView
    {
        $cart = $this->session->getCart();
        if ($cart === null) {
            return new CartView([], '0.00', 0, []);
        }
        $cartUid = (int)$cart['uid'];
        $notices = [];
        $lines = [];
        $subtotal = Amount::zero();
        $count = 0;
        $consumed = [];

        foreach ($this->repository->findItems($cartUid) as $item) {
            $title = (string)$item['title'];
            $bought = $this->catalog->findByUid((int)$item['product'], true);
            $parent = (int)$item['parent_product'] > 0 ? $this->catalog->findByUid((int)$item['parent_product']) : null;
            $valid = $bought !== null
                && $this->types->has((string)$bought['product_type'])
                && $this->types->get((string)$bought['product_type'])->isDirectlyPurchasable()
                && ((int)$item['parent_product'] === 0 ? (int)$bought['parent'] === 0 : ($parent !== null && (int)$bought['parent'] === (int)$parent['uid']));
            if (!$valid) {
                $this->repository->removeItem($cartUid, (int)$item['uid']);
                $notices[] = $this->notice('warning', 'line_unavailable', [$title]);
                continue;
            }

            $optionsProduct = $parent !== null ? (int)$parent['uid'] : (int)$bought['uid'];
            try {
                $stored = $item['options'] ? (array)json_decode((string)$item['options'], true) : [];
                $storedLinks = (array)($stored[DownloadableLinkResolver::OPTION_KEY] ?? []);
                unset($stored[DownloadableLinkResolver::OPTION_KEY]);
                $options = $this->customOptions->normalize($optionsProduct, $stored);
                // links are checked again: a removed optional link is no longer charged, a new free link included
                $links = $this->downloadLinks->normalize((int)$bought['uid'], $storedLinks);
            } catch (CartException) {
                // an option was removed or became required: the customer has to choose again
                $this->repository->removeItem($cartUid, (int)$item['uid']);
                $notices[] = $this->notice('warning', 'line_options_changed', [$title]);
                continue;
            }

            $quantity = (int)$item['quantity'];
            $stock = $this->stock($bought);
            $maxQuantity = self::MAX_QUANTITY;
            $limits = SaleQuantity::limits($bought, $parent);
            if ($stock !== null && $limits['min'] > 1 && $stock - ($consumed[(int)$bought['uid']] ?? 0) < $limits['min']) {
                // less stock than the minimum: one notice that says so, not "reduced" and then "removed"
                $this->repository->removeItem($cartUid, (int)$item['uid']);
                $notices[] = $this->notice('warning', 'line_below_minimum', [$title, $limits['min']]);
                continue;
            }
            if ($stock !== null) {
                $available = $stock - ($consumed[(int)$bought['uid']] ?? 0);
                if ($available <= 0) {
                    $this->repository->removeItem($cartUid, (int)$item['uid']);
                    $notices[] = $this->notice('warning', 'line_out_of_stock', [$title]);
                    continue;
                }
                if ($quantity > $available) {
                    $quantity = $available;
                    $this->repository->setQuantity($cartUid, (int)$item['uid'], $quantity);
                    $notices[] = $this->notice('warning', 'quantity_reduced', [$title, $quantity]);
                }
                $maxQuantity = min($maxQuantity, $available);
            }
            // minimum, maximum and steps of the product: the nearest allowed quantity, with a notice
            $allowed = SaleQuantity::adjust($quantity, $limits, $stock !== null ? $stock - ($consumed[(int)$bought['uid']] ?? 0) : null);
            if ($allowed === null) {
                $this->repository->removeItem($cartUid, (int)$item['uid']);
                $notices[] = $this->notice('warning', 'line_below_minimum', [$title, $limits['min']]);
                continue;
            }
            if ($allowed !== $quantity) {
                $notices[] = $this->notice('warning', match (true) {
                    $quantity < $limits['min'] => 'quantity_raised_min',
                    $limits['max'] > 0 && $quantity > $limits['max'] => 'quantity_reduced_max',
                    $stock !== null && $allowed < $quantity => 'quantity_reduced',
                    default => 'quantity_step',
                }, [$title, $allowed, $limits['min'], $limits['max'], $limits['step']]);
                $quantity = $allowed;
                $this->repository->setQuantity($cartUid, (int)$item['uid'], $quantity);
            }
            if ($limits['max'] > 0) {
                $maxQuantity = min($maxQuantity, $limits['max']);
            }
            $consumed[(int)$bought['uid']] = ($consumed[(int)$bought['uid']] ?? 0) + $quantity;

            try {
                $price = $this->types->get((string)$bought['product_type'])->calculatePrice($bought, $priceContext->withQuantity($quantity));
            } catch (NotPriceableException|SelectionRequiredException) {
                $this->repository->removeItem($cartUid, (int)$item['uid']);
                $notices[] = $this->notice('warning', 'line_unavailable', [$title]);
                continue;
            }
            $surcharge = $this->customOptions->surcharge($optionsProduct, $options, $price->unitPrice)
                ->add($this->downloadLinks->surcharge((int)$bought['uid'], $links));
            $unit = $price->unitPrice->add($surcharge);
            $regular = $price->regularPrice->add($surcharge);
            // price on request: shown without a price, not part of the subtotal
            $onRequest = (bool)($bought['request_only'] ?? false) || (bool)($parent['request_only'] ?? false);
            if ($onRequest) {
                $unit = Amount::zero();
                $regular = Amount::zero();
            }
            // the row total is rounded per line, the subtotal is the sum of what the customer sees
            $rowTotal = new Amount($unit->multiply($quantity)->toDecimalString(2));
            $subtotal = $subtotal->add($rowTotal);
            $count += $quantity;

            $lines[] = new CartLineView(
                (int)$item['uid'],
                $parent !== null ? (int)$parent['uid'] : (int)$bought['uid'],
                $parent !== null ? (string)$parent['title'] : (string)$bought['title'],
                (string)$bought['sku'],
                $this->views->image($bought) ?? ($parent !== null ? $this->views->image($parent) : null),
                $parent !== null ? $this->views->variantValues($parent, $bought, $language) : [],
                $this->customOptions->describe($optionsProduct, $options),
                $quantity,
                $maxQuantity,
                $unit->toDecimalString(2),
                $regular->toDecimalString(2),
                $unit->isLessThan($regular),
                $rowTotal->toDecimalString(2),
                (int)$bought['uid'],
                $parent !== null ? (int)$parent['uid'] : 0,
                (string)$bought['product_type'],
                (string)($bought['tax_class'] ?? '') ?: 'standard',
                $this->types->get((string)$bought['product_type'])->isShippable(),
                $links,
                $this->downloadLinks->titles((int)$bought['uid'], $links),
                // weight of one piece in kg and its dimensions in cm (the variant's own)
                (string)($bought['weight'] ?? '0'),
                (string)($bought['length'] ?? '0'),
                (string)($bought['width'] ?? '0'),
                (string)($bought['height'] ?? '0'),
                $onRequest,
                quantityStep: $limits['step'],
            );
        }

        if (!$takeNotices && $notices !== []) {
            // repairs found in the background are still shown on the next display of the cart page
            foreach ($notices as $notice) {
                $this->repository->addNotice($cartUid, $notice['type'], $notice['key'], $notice['arguments']);
            }
            $notices = [];
        }
        return new CartView(
            $lines,
            $subtotal->toDecimalString(2),
            $count,
            $takeNotices ? [...$this->repository->takeNotices($cartUid), ...$notices] : [],
            // read again: the repairs above may have changed the revision
            $this->version($cartUid),
        );
    }

    /**
     * Free items of the applied cart rules as extra lines (price 0, not stored in the cart: they come and go with the
     * rule). A gift needs a purchasable product without required options and enough stock beside what the cart already
     * holds of it – else it is left out, the order must not fail over a present.
     *
     * @param list<array{rule: int, title: string, product: int, quantity: int}> $gifts
     * @return list<CartLineView>
     */
    public function giftLines(array $gifts, CartView $cart, PriceContext $priceContext, SiteLanguage $language): array
    {
        $consumed = [];
        foreach ($cart->lines as $line) {
            $consumed[$line->productUid] = ($consumed[$line->productUid] ?? 0) + $line->quantity;
        }
        $lines = [];
        foreach ($gifts as $gift) {
            $bought = $this->catalog->findByUid($gift['product'], true);
            if ($bought === null || !$this->types->has((string)$bought['product_type']) || !$this->types->get((string)$bought['product_type'])->isDirectlyPurchasable()) {
                continue;
            }
            $parent = (int)$bought['parent'] > 0 ? $this->catalog->findByUid((int)$bought['parent']) : null;
            if ((int)$bought['parent'] > 0 && $parent === null) {
                continue;
            }
            try {
                $this->customOptions->normalize($parent !== null ? (int)$parent['uid'] : (int)$bought['uid'], []);
            } catch (CartException) {
                continue; // required options: nobody chose them
            }
            $quantity = $gift['quantity'];
            $stock = $this->stock($bought);
            if ($stock !== null) {
                $quantity = min($quantity, $stock - ($consumed[(int)$bought['uid']] ?? 0));
            }
            if ($quantity <= 0) {
                continue;
            }
            $consumed[(int)$bought['uid']] = ($consumed[(int)$bought['uid']] ?? 0) + $quantity;
            try {
                $regular = $this->types->get((string)$bought['product_type'])->calculatePrice($bought, $priceContext->withQuantity($quantity))->unitPrice;
            } catch (NotPriceableException|SelectionRequiredException) {
                $regular = Amount::zero();
            }
            $lines[] = new CartLineView(
                // negative: never collides with a cart item, and stays the same for the same rule
                -$gift['rule'],
                $parent !== null ? (int)$parent['uid'] : (int)$bought['uid'],
                $parent !== null ? (string)$parent['title'] : (string)$bought['title'],
                (string)$bought['sku'],
                $this->views->image($bought) ?? ($parent !== null ? $this->views->image($parent) : null),
                $parent !== null ? $this->views->variantValues($parent, $bought, $language) : [],
                [],
                $quantity,
                $quantity,
                '0.00',
                $regular->toDecimalString(2),
                !$regular->isZero(),
                '0.00',
                (int)$bought['uid'],
                $parent !== null ? (int)$parent['uid'] : 0,
                (string)$bought['product_type'],
                (string)($bought['tax_class'] ?? '') ?: 'standard',
                $this->types->get((string)$bought['product_type'])->isShippable(),
                [],
                [],
                (string)($bought['weight'] ?? '0'),
                (string)($bought['length'] ?? '0'),
                (string)($bought['width'] ?? '0'),
                (string)($bought['height'] ?? '0'),
                false,
                true,
                $gift['title'],
            );
        }
        return $lines;
    }

    /**
     * Custom options plus the bought download links (only for products with links).
     *
     * @param array<string, string|list<int>> $options
     * @return array<string, string|list<int>>
     */
    private function withLinks(int $product, array $options, array $chosenLinks): array
    {
        $links = $this->downloadLinks->normalize($product, $chosenLinks);
        return $links === [] ? $options : $options + [DownloadableLinkResolver::OPTION_KEY => $links];
    }

    /** Opaque id of cart + revision; no cart uid in the browser. */
    private function version(int $cart): string
    {
        $revision = (int)($this->repository->findCart($cart)['revision'] ?? 0);
        return substr($this->hashService->hmac($cart . ':' . $revision, 'ws_commerce_cart_version'), 0, 16);
    }

    /** @return array{0: array<string, mixed>, 1: int, 2: int, 3: array<string, string|list<int>>, 4: string} */
    private function configurableLine(array $row, int $variant, int $quantity, array $options): array
    {
        $chosen = null;
        foreach ($this->catalog->findVariants((int)$row['uid']) as $candidate) {
            if ((int)$candidate['uid'] === $variant) {
                $chosen = $candidate;
            }
        }
        if ($chosen === null) {
            throw new CartException('variant_required', [(string)$row['title']]);
        }
        return [$chosen, (int)$row['uid'], $this->quantity($quantity), $this->customOptions->normalize((int)$row['uid'], $options), (string)$row['title']];
    }

    /** @return list<array{0: array<string, mixed>, 1: int, 2: int, 3: array<string, string|list<int>>, 4: string}> */
    private function groupedLines(array $row, array $parts): array
    {
        $lines = [];
        foreach ($this->catalog->findLinked((int)$row['uid'], 'grouped') as $part) {
            $quantity = $parts[(int)$part['uid']] ?? $parts[(string)$part['uid']] ?? 0;
            if (!is_numeric($quantity) || (int)$quantity <= 0) {
                continue;
            }
            if ((int)$part['parent'] > 0 || !$this->types->has((string)$part['product_type']) || !$this->types->get((string)$part['product_type'])->isDirectlyPurchasable()) {
                throw new CartException('not_purchasable', [(string)$part['title']]);
            }
            // parts are added without custom options: a part with required options must be bought on its own page
            $lines[] = [$part, 0, $this->quantity((int)$quantity), $this->customOptions->normalize((int)$part['uid'], []), (string)$part['title']];
        }
        if ($lines === []) {
            throw new CartException('quantity_missing', [(string)$row['title']]);
        }
        return $lines;
    }

    private function quantity(int $quantity): int
    {
        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            throw new CartException('quantity_invalid', [self::MAX_QUANTITY]);
        }
        return $quantity;
    }

    /** null = no stock limit (type without own stock, e.g. downloadable, or backorders allowed) */
    private function stock(array $row): ?int
    {
        $type = (string)$row['product_type'];
        if (!$this->types->has($type) || !$this->types->get($type)->hasOwnStock() || (bool)($row['backorders'] ?? false)) {
            return null;
        }
        return max(0, (int)$row['stock']);
    }

    /** @return array<int, int> product uid => pieces in the cart */
    private function quantitiesByProduct(int $cart): array
    {
        $result = [];
        foreach ($this->repository->findItems($cart) as $item) {
            $result[(int)$item['product']] = ($result[(int)$item['product']] ?? 0) + (int)$item['quantity'];
        }
        return $result;
    }

    /** @param list<string|int> $arguments */
    private function notice(string $type, string $key, array $arguments = []): array
    {
        return ['type' => $type, 'key' => $key, 'arguments' => $arguments];
    }
}
