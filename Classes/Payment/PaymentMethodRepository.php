<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

use WapplerSystems\Commerce\Checkout\MethodRecordRepository;
use WapplerSystems\Commerce\Pricing\Amount;

final class PaymentMethodRepository extends MethodRecordRepository
{
    private const TABLE = 'tx_wscommerce_domain_model_paymentmethod';

    /**
     * Methods allowed for country of the billing address, currency, customer groups, order total (goods + shipping)
     * and the chosen shipping method (0 = order without shipping).
     *
     * @param list<int> $storagePids
     * @param list<int> $customerGroups
     * @return list<array<string, mixed>>
     */
    public function findAvailable(array $storagePids, string $country, string $currency, array $customerGroups, Amount $total, int $shippingMethod = 0): array
    {
        return array_values(array_filter(
            $this->findVisible(self::TABLE, $storagePids),
            static function (array $row) use ($country, $currency, $customerGroups, $total, $shippingMethod): bool {
                $shipping = array_filter(array_map('intval', explode(',', (string)($row['shipping_methods'] ?? ''))));
                $currencies = array_filter(array_map('trim', explode(',', strtoupper((string)$row['currencies']))));
                $groups = array_filter(array_map('intval', explode(',', (string)$row['customer_groups'])));
                $min = $row['min_order_total'];
                $max = $row['max_order_total'];
                return self::allowsCountry($row, $country)
                    && ($shipping === [] || in_array($shippingMethod, $shipping, true))
                    && ($currencies === [] || in_array(strtoupper($currency), $currencies, true))
                    && ($groups === [] || array_intersect($groups, $customerGroups) !== [])
                    && ($min === null || $min === '' || !$total->isLessThan(new Amount((string)$min)))
                    && ($max === null || $max === '' || !(new Amount((string)$max))->isLessThan($total));
            }
        ));
    }

    /**
     * All visible payment methods of the storage folders in the current language, ordered like in the backend – without
     * the checkout's limits (country, shipping method, total, customer group), for lists such as a footer.
     *
     * @param list<int> $storagePids
     * @return list<array<string, mixed>>
     */
    public function findListed(array $storagePids): array
    {
        return $this->findVisible(self::TABLE, $storagePids);
    }

    /** Fee of the method: fixed, or a percentage of goods + shipping. */
    public static function fee(array $method, Amount $total): Amount
    {
        $fee = (string)($method['fee'] ?? '0');
        if ($fee === '' || bccomp($fee, '0', Amount::SCALE) <= 0) {
            return Amount::zero();
        }
        return ($method['fee_type'] ?? 'fixed') === 'percent'
            ? new Amount($total->multiply(bcdiv($fee, '100', Amount::SCALE + 4))->toDecimalString(2))
            : new Amount($fee);
    }
}
