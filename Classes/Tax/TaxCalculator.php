<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tax;

use WapplerSystems\Commerce\Pricing\Amount;

/**
 * Tax per rate on the TOTAL of all amounts with that rate (lines, shipping, fee), rounded once – what an invoice
 * shows. The single amounts get their share by delta rounding: each takes round(running exact sum) minus what was
 * already given out, so the shares always add up to the rate total (Magento "calculation based on total").
 * Prices including tax (B2C, CH/EU default): tax = gross × rate / (100 + rate); excluding: tax = net × rate / 100.
 */
final class TaxCalculator
{
    /** @var array<string, array{exact: string, given: Amount}> running sums per rate of the current calculation */
    private array $running = [];

    public function reset(): void
    {
        $this->running = [];
    }

    /**
     * Share of one amount in the tax of its rate (delta rounding). Call reset() before a new calculation.
     *
     * @return array{gross: Amount, net: Amount, tax: Amount}
     */
    public function share(Amount $amount, string $rate, bool $includesTax): array
    {
        $amount = new Amount($amount->toDecimalString(2));
        if (bccomp($rate, '0', Amount::SCALE) <= 0) {
            return ['gross' => $amount, 'net' => $amount, 'tax' => Amount::zero()];
        }
        $factor = $includesTax ? bcdiv($rate, bcadd('100', $rate, Amount::SCALE), 12) : bcdiv($rate, '100', 12);
        $state = $this->running[$rate] ?? ['exact' => '0', 'given' => Amount::zero()];
        $exact = bcadd($state['exact'], bcmul((string)$amount, $factor, 12), 12);
        $target = new Amount((new Amount(bcadd($exact, '0', Amount::SCALE + 4)))->toDecimalString(2));
        $tax = $target->subtract($state['given']);
        $this->running[$rate] = ['exact' => $exact, 'given' => $target];
        return $includesTax
            ? ['gross' => $amount, 'net' => $amount->subtract($tax), 'tax' => $tax]
            : ['gross' => $amount->add($tax), 'net' => $amount, 'tax' => $tax];
    }

    /** @return array{gross: Amount, net: Amount, tax: Amount} */
    public function split(Amount $amount, string $rate, bool $includesTax): array
    {
        $amount = new Amount($amount->toDecimalString(2));
        if (bccomp($rate, '0', Amount::SCALE) <= 0) {
            return ['gross' => $amount, 'net' => $amount, 'tax' => Amount::zero()];
        }
        if ($includesTax) {
            $factor = bcdiv($rate, bcadd('100', $rate, Amount::SCALE), Amount::SCALE + 6);
            $tax = new Amount($amount->multiply($factor)->toDecimalString(2));
            return ['gross' => $amount, 'net' => $amount->subtract($tax), 'tax' => $tax];
        }
        $tax = new Amount($amount->multiply(bcdiv($rate, '100', Amount::SCALE + 6))->toDecimalString(2));
        return ['gross' => $amount->add($tax), 'net' => $amount, 'tax' => $tax];
    }
}
