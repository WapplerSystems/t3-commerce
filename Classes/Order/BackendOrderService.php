<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Cart\CartRepository;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Checkout\CheckoutSummary;
use WapplerSystems\Commerce\Payment\OnlinePaymentProviderInterface;
use WapplerSystems\Commerce\Payment\PaymentProviderRegistry;
use WapplerSystems\Commerce\Pricing\PriceContext;

/**
 * Orders entered in the backend (Magento: Sales > Orders > Create New Order) – phone and mail orders, reorders.
 *
 * Runs through the shop's own path: a temporary cart (CartService – stock, options, prices), the checkout
 * calculation (customer group prices, price rules, coupon, shipping, tax, reverse charge) and OrderService::place()
 * (numbers, stock booking, events). Prices are those the customer would get in the shop. Only offline payment methods
 * can be chosen: nobody can pay online on the customer's behalf. The temporary cart is always removed again.
 */
final class BackendOrderService
{
    public function __construct(
        private readonly CartSession $session,
        private readonly CartService $cart,
        private readonly CartRepository $carts,
        private readonly CheckoutCalculator $calculator,
        private readonly OrderService $orders,
        private readonly PaymentProviderRegistry $providers,
        private readonly ConnectionPool $connectionPool,
    ) {}

    /**
     * Calculates the order without storing it.
     *
     * @param list<array{sku: string, quantity: int}> $lines
     * @return array{summary: ?CheckoutSummary, errors: list<array{key: string, arguments: list<string|int>, cart?: array{reason: string, arguments: list<string|int>}}>}
     */
    public function preview(Site $site, array $lines, CheckoutData $data, int $feUser): array
    {
        return $this->run($site, $lines, $data, $feUser, null);
    }

    /**
     * @param list<array{sku: string, quantity: int}> $lines
     * @return array{summary: ?CheckoutSummary, errors: list<array{key: string, arguments: list<string|int>}>, order?: array<string, mixed>}
     */
    public function place(Site $site, array $lines, CheckoutData $data, int $feUser, int $backendUser, bool $notify): array
    {
        return $this->run($site, $lines, $data, $feUser, ['backendUser' => $backendUser, 'notify' => $notify]);
    }

    /**
     * Offline payment methods of the folder (online ones are left out).
     *
     * @param list<array<string, mixed>> $methods
     * @return list<array<string, mixed>>
     */
    public function offlineMethods(array $methods): array
    {
        return array_values(array_filter($methods, fn(array $m) => $this->providers->has((string)$m['provider'])
            && !$this->providers->get((string)$m['provider']) instanceof OnlinePaymentProviderInterface));
    }

    /** A customer account by e-mail (only when exactly one matches). @return array<string, mixed>|null */
    public function findCustomer(string $email): ?array
    {
        if (trim($email) === '') {
            return null;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('fe_users');
        $rows = $qb->select('uid', 'username', 'email', 'first_name', 'last_name', 'usergroup', 'pid')->from('fe_users')
            ->where($qb->expr()->eq('email', $qb->createNamedParameter(trim($email))))
            ->setMaxResults(2)->executeQuery()->fetchAllAssociative();
        return count($rows) === 1 ? $rows[0] : null;
    }

    /**
     * Lines of an existing order as form lines (reorder); the SKUs are looked up again when calculating.
     *
     * @return list<array{sku: string, quantity: int}>
     */
    public static function linesOf(array $items): array
    {
        return array_values(array_map(static fn(array $i) => ['sku' => (string)$i['sku'], 'quantity' => (int)$i['quantity']], array_filter($items, static fn(array $i) => (string)$i['sku'] !== '')));
    }

    private function run(Site $site, array $lines, CheckoutData $data, int $feUser, ?array $placeWith): array
    {
        $settings = CheckoutSettings::fromSite($site);
        $language = $site->getDefaultLanguage();
        $errors = [];
        // a fresh guest cart of this request only (no cookie, no frontend user)
        $this->session->initialize((new ServerRequest($site->getBase()))
            ->withAttribute('site', $site)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams(['HTTPS' => 'on', 'HTTP_HOST' => $site->getBase()->getHost() ?: 'localhost', 'SCRIPT_NAME' => '/index.php'])));
        try {
            foreach ($lines as $i => $line) {
                $sku = trim($line['sku']);
                if ($sku === '' || $line['quantity'] <= 0) {
                    continue;
                }
                $product = $this->product($sku, $settings->storagePids);
                if ($product === null) {
                    $errors[] = ['key' => 'create.error.sku', 'arguments' => [$sku]];
                    continue;
                }
                try {
                    // a variant SKU is added as variant of its configurable parent
                    (int)$product['parent'] > 0 && $this->isConfigurable((int)$product['parent'])
                        ? $this->cart->add((int)$product['parent'], $line['quantity'], (int)$product['uid'])
                        : $this->cart->add((int)$product['uid'], $line['quantity']);
                } catch (CartException $e) {
                    $errors[] = ['key' => 'create.error.cart', 'arguments' => [$sku], 'cart' => ['reason' => $e->reason, 'arguments' => $e->arguments]];
                }
            }
            if ($this->session->getCart() === null) {
                return ['summary' => null, 'errors' => $errors ?: [['key' => 'create.error.empty', 'arguments' => []]]];
            }
            $context = new PriceContext($this->groups($feUser), '1', null, $site->getIdentifier());
            $summary = $this->calculator->calculate($data, $settings, $context, $language, false, $feUser);
            if ($summary->paymentMethod !== null && $this->offlineMethods([$summary->paymentMethod]) === []) {
                $errors[] = ['key' => 'create.error.onlinePayment', 'arguments' => [(string)$summary->paymentMethod['title']]];
            }
            if ($placeWith === null || $errors !== []) {
                return ['summary' => $summary, 'errors' => $errors];
            }
            try {
                $placed = $this->orders->place($data, $summary, $settings, $site, $language, $feUser, $placeWith['backendUser'], $placeWith['notify']);
            } catch (CartException $e) {
                return ['summary' => $summary, 'errors' => [['key' => 'create.error.place', 'arguments' => [], 'cart' => ['reason' => $e->reason, 'arguments' => $e->arguments]]]];
            }
            return ['summary' => $summary, 'errors' => [], 'order' => $placed['order']];
        } finally {
            $cart = $this->session->getCart();
            if ($cart !== null) {
                $this->carts->delete((int)$cart['uid']);
            }
            $this->session->forget();
        }
    }

    /** Product by SKU in the shop's folders (default language, not deleted; hidden ones are refused by the cart). */
    private function product(string $sku, array $storagePids): ?array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('tx_wscommerce_domain_model_product');
        $qb->getRestrictions()->removeAll();
        $qb->select('uid', 'parent')->from('tx_wscommerce_domain_model_product')->where(
            $qb->expr()->eq('sku', $qb->createNamedParameter($sku)),
            $qb->expr()->eq('sys_language_uid', 0),
            $qb->expr()->eq('deleted', 0),
        )->setMaxResults(1);
        if ($storagePids !== []) {
            $qb->andWhere($qb->expr()->in('pid', $qb->createNamedParameter($storagePids, Connection::PARAM_INT_ARRAY)));
        }
        $row = $qb->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    private function isConfigurable(int $product): bool
    {
        return $this->connectionPool->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->select(['product_type'], 'tx_wscommerce_domain_model_product', ['uid' => $product])->fetchOne() === 'configurable';
    }

    /** @return list<int> */
    private function groups(int $feUser): array
    {
        if ($feUser <= 0) {
            return [];
        }
        $groups = (string)$this->connectionPool->getConnectionForTable('fe_users')->select(['usergroup'], 'fe_users', ['uid' => $feUser])->fetchOne();
        return array_map('intval', array_filter(explode(',', $groups)));
    }
}
