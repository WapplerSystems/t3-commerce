<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use WapplerSystems\Commerce\Cart\CartRepository;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Checkout\CheckoutSummary;
use WapplerSystems\Commerce\Order\Event\OrderPlacedEvent;
use WapplerSystems\Commerce\Order\Event\PaymentStatusChangedEvent;
use WapplerSystems\Commerce\Payment\PaymentProviderRegistry;
use WapplerSystems\Commerce\Payment\PaymentResult;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\ProductType\ProductTypeRegistry;
use WapplerSystems\Commerce\Promotion\CouponUsageService;

/**
 * Turns the checked checkout into an order. One transaction: stock is booked with a conditional UPDATE (two
 * customers buying the last piece at the same time: one gets it, the other gets "sold out meanwhile"), the order
 * number is drawn, order and lines are written, the cart is deleted. Afterwards: event, payment, mails.
 */
final class OrderService
{
    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly CartSession $session,
        private readonly CartRepository $carts,
        private readonly OrderNumberGenerator $numbers,
        private readonly OrderRepository $orders,
        private readonly ProductTypeRegistry $types,
        private readonly PaymentProviderRegistry $providers,
        private readonly OrderMailer $mailer,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly CacheManager $cacheManager,
        private readonly Context $context,
        private readonly LoggerInterface $logger,
        private readonly LanguageServiceFactory $languageServiceFactory,
        private readonly CouponUsageService $coupons,
    ) {}

    /**
     * @return array{order: array<string, mixed>, token: string, payment: PaymentResult}
     * @throws CartException stock ran out in the meantime – nothing was written
     */
    public function place(CheckoutData $data, CheckoutSummary $summary, CheckoutSettings $settings, Site $site, SiteLanguage $language, int $feUser): array
    {
        $cart = $this->session->getCart() ?? throw new CartException('cart_empty');
        if ($summary->cart->lines === [] || $summary->paymentMethod === null || ($summary->needsShipping && $summary->shippingMethod === null)) {
            throw new CartException('cart_empty');
        }
        $before = $this->eventDispatcher->dispatch(new Event\BeforeOrderPlacedEvent($data, $summary, $settings, $site->getIdentifier(), $feUser));
        if ($before->getRefusal() !== null) {
            throw new CartException($before->getRefusal(), $before->getRefusalArguments());
        }
        $token = bin2hex(random_bytes(32));
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $connection = $this->connectionPool->getConnectionForTable(OrderRepository::TABLE);
        $soldOut = [];
        $lowStock = [];
        $remainingStock = [];

        $connection->beginTransaction();
        try {
            foreach ($summary->cart->lines as $line) {
                if (!$this->types->has($line->productType) || !$this->types->get($line->productType)->hasOwnStock()) {
                    continue;
                }
                // with backorders the stock may go below 0
                $booked = $connection->executeStatement(
                    'UPDATE ' . ProductRowRepository::TABLE . ' SET stock = stock - ? WHERE uid = ? AND (stock >= ? OR backorders = 1)',
                    [$line->quantity, $line->productUid, $line->quantity],
                    [Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_INT]
                );
                if ($booked === 0) {
                    throw new CartException('sold_out_meanwhile', [$line->title]);
                }
                $remaining = (int)$connection->executeQuery('SELECT stock FROM ' . ProductRowRepository::TABLE . ' WHERE uid = ?', [$line->productUid])->fetchOne();
                $remainingStock[$line->productUid] = $remaining;
                if ($remaining <= 0) {
                    $soldOut[] = $line->productUid;
                }
                // crossed the low-stock threshold with this order: the shop is told once per crossing
                if ($settings->lowStockThreshold > 0 && $remaining <= $settings->lowStockThreshold && $remaining + $line->quantity > $settings->lowStockThreshold) {
                    $lowStock[] = ['uid' => $line->productUid, 'title' => $line->title, 'sku' => $line->sku, 'stock' => $remaining];
                }
            }

            $delivery = $data->deliveryAddress();
            $order = [
                'pid' => $settings->orderStoragePid,
                'crdate' => $now,
                'tstamp' => $now,
                'order_number' => $this->numbers->next($connection, $settings->orderNumberPrefix),
                'site' => $site->getIdentifier(),
                'order_language' => $language->getLanguageId(),
                'status' => 'new',
                'payment_status' => 'pending',
                'fe_user' => $feUser,
                'email' => $data->email,
                'phone' => $data->phone,
                'shipping_same' => $summary->needsShippingAddress ? (int)$data->shippingSame : 1,
                'shipping_method' => (int)($summary->shippingMethod['uid'] ?? 0),
                'shipping_title' => (string)($summary->shippingMethod['title'] ?? ''),
                'payment_method' => (int)$summary->paymentMethod['uid'],
                'payment_title' => (string)$summary->paymentMethod['title'],
                'payment_provider' => (string)$summary->paymentMethod['provider'],
                'currency' => $summary->currency,
                'prices_include_tax' => (int)$summary->pricesIncludeTax,
                'subtotal' => $summary->goodsTotal,
                'shipping_total' => $summary->shippingCost,
                'payment_fee' => $summary->paymentFee,
                'shipping_tax_rate' => $summary->shippingTaxRate,
                'shipping_tax' => $summary->shippingTax,
                'payment_fee_tax_rate' => $summary->paymentTaxRate,
                'payment_fee_tax' => $summary->paymentTax,
                'tax_total' => $summary->taxTotal,
                'grand_total' => $summary->grandTotal,
                'tax_breakdown' => json_encode($summary->taxLines),
                'discount_total' => $summary->discountTotal(),
                'discounts' => json_encode($summary->discount->discounts, JSON_UNESCAPED_UNICODE),
                'coupon_code' => $summary->discount->couponCode,
                'comment' => $data->comment,
                'buyer_reference' => $data->buyerReference,
                'buyer_vat_id' => $data->buyerVatId,
                'access_token_hash' => hash('sha256', $token),
            ];
            // own columns from listeners; the extension's fields win
            $order += $before->getAdditionalFields();
            foreach (CheckoutData::ADDRESS_FIELDS as $field) {
                $order['billing_' . $field] = (string)($data->billing[$field] ?? '');
                // no delivery (download, service) or pickup: no shipping address on the order
                $order['shipping_' . $field] = $summary->needsShippingAddress ? (string)($delivery[$field] ?? '') : '';
            }
            $connection->insert(OrderRepository::TABLE, $order);
            $order['uid'] = (int)$connection->lastInsertId();

            $items = [];
            $downloadsLabel = $this->languageServiceFactory->createFromSiteLanguage($language)
                ->sL('LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:cart.downloads') ?: 'Downloads';
            foreach ($summary->cart->lines as $sorting => $line) {
                $details = array_merge(
                    array_map(static fn($axis) => $axis->label . ': ' . $axis->text, $line->variant),
                    array_map(static fn(array $option) => $option['title'] . ': ' . $option['value'], $line->options),
                    $line->linkTitles !== [] ? [$downloadsLabel . ': ' . implode(', ', $line->linkTitles)] : [],
                );
                $item = [
                    'pid' => $settings->orderStoragePid,
                    'crdate' => $now,
                    'tstamp' => $now,
                    'sorting' => ($sorting + 1) * 256,
                    'order_uid' => $order['uid'],
                    'product' => $line->productUid,
                    'parent_product' => $line->parentUid,
                    'product_type' => $line->productType,
                    'sku' => $line->sku,
                    'title' => $line->title,
                    'details' => implode("\n", $details),
                    'options' => json_encode($line->options, JSON_UNESCAPED_UNICODE),
                    'downloadable_links' => implode(',', $line->linkUids),
                    'quantity' => $line->quantity,
                    'unit_price' => $line->unitPrice,
                    'row_total' => $line->rowTotal,
                    'tax_class' => $line->taxClass,
                    'tax_rate' => $summary->lineTaxes[$line->uid]['rate'] ?? '0',
                    'tax_amount' => $summary->lineTaxes[$line->uid]['tax'] ?? '0',
                    'discount_amount' => isset($summary->discount->lineDiscounts[$line->uid]) ? $summary->discount->lineDiscounts[$line->uid]->toDecimalString(2) : '0',
                ];
                $connection->insert(OrderRepository::ITEM_TABLE, $item);
                $item['uid'] = (int)$connection->lastInsertId();
                $items[] = $item;
            }

            if ($summary->discount->couponRule !== null) {
                $this->coupons->book($connection, $summary->discount->couponRule, $order['uid'], $feUser, $data->email, $summary->discount->couponCode, $now);
            }

            $this->carts->delete((int)$cart['uid']);
            $connection->commit();
            $this->session->forget();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->flushProductCaches($summary, $soldOut);
        $this->eventDispatcher->dispatch(new OrderPlacedEvent($order, $items));
        if ($remainingStock !== []) {
            $this->eventDispatcher->dispatch(new Event\AfterStockBookedEvent($order, $remainingStock, $soldOut, $lowStock));
        }

        $payment = $this->initiatePayment($order);
        $order['payment_status'] = $payment->paymentStatus;

        if ($lowStock !== []) {
            try {
                $this->mailer->sendLowStock($lowStock, $settings, $site);
            } catch (\Throwable $e) {
                $this->logger->error('Low-stock mail failed: {message}', ['message' => $e->getMessage()]);
            }
        }

        try {
            $this->mailer->sendConfirmation($order, $items, $settings, $site, \WapplerSystems\Commerce\Invoice\InvoiceMiddleware::url($site, $token));
        } catch (\Throwable $e) {
            // the order exists: a mail problem must not turn it into an error page
            $this->logger->error('Order {number}: confirmation mail failed: {message}', ['number' => $order['order_number'], 'message' => $e->getMessage()]);
        }
        return ['order' => $order, 'token' => $token, 'payment' => $payment];
    }

    private function initiatePayment(array $order): PaymentResult
    {
        $provider = (string)$order['payment_provider'];
        try {
            $result = $this->providers->get($provider)->initiate($order);
        } catch (\Throwable $e) {
            $this->logger->error('Order {number}: payment provider {provider} failed: {message}', ['number' => $order['order_number'], 'provider' => $provider, 'message' => $e->getMessage()]);
            $result = PaymentResult::failed($e->getMessage());
        }
        if ($result->paymentStatus !== 'pending') {
            $this->orders->updatePaymentStatus((int)$order['uid'], $result->paymentStatus);
            // the same event as a change in the backend: e.g. downloads are released for an order paid online
            $this->eventDispatcher->dispatch(new PaymentStatusChangedEvent(
                $this->orders->findByUid((int)$order['uid']) ?? $order,
                'pending',
                $result->paymentStatus,
                0
            ));
        }
        return $result;
    }

    /**
     * Stock is shown on detail pages and in listings: flush the bought products (and their configurable parents);
     * listings only when a product is sold out, otherwise every order would empty all listing caches.
     *
     * @param list<int> $soldOut
     */
    private function flushProductCaches(CheckoutSummary $summary, array $soldOut): void
    {
        $tags = [];
        foreach ($summary->cart->lines as $line) {
            $tags[] = ProductRowRepository::TABLE . '_' . $line->productUid;
            if ($line->parentUid > 0) {
                $tags[] = ProductRowRepository::TABLE . '_' . $line->parentUid;
            }
        }
        if ($soldOut !== []) {
            $tags[] = ProductRowRepository::TABLE;
        }
        $this->cacheManager->flushCachesInGroupByTags('pages', array_values(array_unique($tags)));
    }
}
