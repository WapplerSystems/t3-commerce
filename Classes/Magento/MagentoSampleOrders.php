<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Magento;

use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Customer\AddressBook;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Order\OrderService;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Refund\CreditMemoService;

/**
 * The orders of the Magento sample customer (SalesSampleData/orders.csv), placed like in the shop: cart of the
 * customer (configurable products by their options) → checkout → OrderService. "refund: yes" is paid and refunded
 * completely with a credit memo.
 */
final readonly class MagentoSampleOrders
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private CartSession $session,
        private CartService $cart,
        private CheckoutCalculator $calculator,
        private OrderService $orders,
        private OrderRepository $orderRepository,
        private OrderWorkflow $workflow,
        private CreditMemoService $creditMemos,
        private AddressBook $addressBook,
    ) {}

    /** @return list<string> order numbers */
    public function place(string $dir, Site $site, int $folder, \Closure $log): array
    {
        $file = rtrim($dir, '/') . '/app/code/Magento/SalesSampleData/fixtures/orders.csv';
        $handle = fopen($file, 'r');
        $header = fgetcsv($handle, null, ',', '"', '');
        $settings = CheckoutSettings::fromSite($site);
        $language = $site->getDefaultLanguage();
        $numbers = [];
        while (($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $row = array_combine($header, $line);
            $customer = $this->connectionPool->getConnectionForTable('fe_users')
                ->select(['uid'], 'fe_users', ['username' => $row['customer_email'], 'pid' => $folder, 'deleted' => 0])->fetchAssociative();
            $address = $customer === false ? null : ($this->addressBook->findForUser((int)$customer['uid'])[0] ?? null);
            if ($customer === false || $address === null) {
                $log('order: customer ' . $row['customer_email'] . ' or address missing');
                continue;
            }
            $feUser = (int)$customer['uid'];
            $this->session->initialize($this->request($site, $feUser));
            $product = json_decode((string)$row['product'], true);
            [$uid, $variant] = $this->product($folder, (string)$product['sku'], (array)($product['configurable_options'] ?? []));
            $this->cart->add($uid, max(1, (int)$product['qty']), $variant);

            $data = CheckoutData::fromArray([
                'email' => $row['customer_email'], 'terms' => 1, 'shipping_same' => 1,
                'shipping_method' => $this->method('tx_wscommerce_domain_model_shippingmethod', $folder, 'Flat Rate'),
                'payment_method' => $this->method('tx_wscommerce_domain_model_paymentmethod', $folder, 'Check / Money order'),
                'billing' => AddressBook::fields($address),
            ]);
            $summary = $this->calculator->calculate($data, $settings, new PriceContext(), $language, false);
            $order = $this->orders->place($data, $summary, $settings, $site, $language, $feUser)['order'];
            $numbers[] = (string)$order['order_number'];
            if (strtolower((string)$row['refund']) === 'yes') {
                $this->workflow->changeBySystem((int)$order['uid'], 'payment_status', 'paid', 'Magento sample data');
                $items = array_column($this->orderRepository->findItems((int)$order['uid']), 'quantity', 'uid');
                $this->creditMemos->create((int)$order['uid'], array_map('intval', $items), (string)$order['shipping_total'], true, 'Refund (Magento sample data)', 0);
            }
            $log(sprintf('order %s%s', $order['order_number'], strtolower((string)$row['refund']) === 'yes' ? ' (refunded)' : ''));
        }
        fclose($handle);
        return $numbers;
    }

    /** Product uid and – for a configurable product – the variant with these options (attribute code => label). */
    private function product(int $folder, string $sku, array $options): array
    {
        $connection = $this->connectionPool->getConnectionForTable('tx_wscommerce_domain_model_product');
        $uid = (int)$connection->select(['uid'], 'tx_wscommerce_domain_model_product', ['sku' => $sku, 'pid' => $folder, 'deleted' => 0, 'sys_language_uid' => 0])->fetchOne();
        if ($options === []) {
            return [$uid, 0];
        }
        // the sample variants are named SKU-SIZE-COLOR
        $variantSku = $sku . '-' . ($options['size'] ?? '') . '-' . ($options['color'] ?? '');
        $variant = (int)$connection->select(['uid'], 'tx_wscommerce_domain_model_product', ['sku' => $variantSku, 'parent' => $uid, 'deleted' => 0, 'sys_language_uid' => 0])->fetchOne();
        return [$uid, $variant];
    }

    private function method(string $table, int $folder, string $title): int
    {
        return (int)$this->connectionPool->getConnectionForTable($table)->select(['uid'], $table, ['pid' => $folder, 'title' => $title, 'deleted' => 0])->fetchOne();
    }

    private function request(Site $site, int $feUser): ServerRequest
    {
        $user = new FrontendUserAuthentication();
        $user->user = ['uid' => $feUser];
        $request = (new ServerRequest((string)$site->getBase() . 'checkout'))
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getDefaultLanguage())
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE)
            ->withAttribute('frontend.user', $user)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams(['HTTPS' => 'on', 'HTTP_HOST' => (string)$site->getBase()->getHost(), 'SCRIPT_NAME' => '/index.php']));
        $GLOBALS['TYPO3_REQUEST'] = $request;
        return $request;
    }
}
