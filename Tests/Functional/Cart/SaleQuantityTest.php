<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Cart;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Cart\SaleQuantity;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Sale quantity limits (min/max/steps) in the cart and product configuration,
 * including variant inheritance and stock boundaries.
 */
final class SaleQuantityTest extends CommerceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The original script used a backend user (even for dead price rule code).
        $this->backendUser();
    }

    #[Test]
    public function limitsRoundMinUpAndMaxDownToStep(): void
    {
        self::assertSame(
            ['min' => 6, 'max' => 18, 'step' => 6],
            SaleQuantity::limits(['min_sale_qty' => 4, 'max_sale_qty' => 20, 'qty_increments' => 6]),
            'limits: min rounded up to a step, max down'
        );
    }

    #[Test]
    public function limitsFallbackToParent(): void
    {
        self::assertSame(
            ['min' => 2, 'max' => 0, 'step' => 2],
            SaleQuantity::limits(['min_sale_qty' => 0, 'qty_increments' => 0], ['min_sale_qty' => 2, 'qty_increments' => 2]),
            'limits: variant falls back to parent'
        );
    }

    #[Test]
    public function adjustQuantityClampsAndSteps(): void
    {
        $limits = ['min' => 6, 'max' => 18, 'step' => 6];

        self::assertSame(
            [6, 12, 18, 6, null],
            [
                SaleQuantity::adjust(1, $limits),
                SaleQuantity::adjust(7, $limits),
                SaleQuantity::adjust(30, $limits),
                SaleQuantity::adjust(14, $limits, 10),
                SaleQuantity::adjust(1, $limits, 5),
            ],
            'adjust: 1 → 6, 7 → 12, 30 → 18, stock 10 → 6, stock 5 → null'
        );
    }

    #[Test]
    public function addRaisesToMinimumAndSetsStepMax(): void
    {
        $filterUid = $this->productUid('DEMO-FILTER-04');
        $this->setProductLimits($filterUid, ['min_sale_qty' => 3, 'max_sale_qty' => 12, 'qty_increments' => 3]);

        $this->initializeCart();
        $this->get(CartService::class)->add($filterUid, 1);

        self::assertSame(
            [[3], ['added', 'quantity_raised_min'], ['3/12']],
            $this->cartState(),
            'add 1 (min 3, steps of 3): raised to 3 with notice, input step 3, max 12'
        );
    }

    #[Test]
    public function updateToNonStepRaisesToNextStep(): void
    {
        $filterUid = $this->productUid('DEMO-FILTER-04');
        $this->setProductLimits($filterUid, ['min_sale_qty' => 3, 'max_sale_qty' => 12, 'qty_increments' => 3]);

        $this->initializeCart();
        $cart = $this->get(CartService::class);
        $cart->add($filterUid, 1);

        $line = $this->firstLineUid();
        $cart->update([$line => 7]);

        self::assertSame(
            [9],
            $this->cartState()[0],
            'update to 7: next step 9'
        );
    }

    #[Test]
    public function addingMoreThanMaxRefuses(): void
    {
        $filterUid = $this->productUid('DEMO-FILTER-04');
        $this->setProductLimits($filterUid, ['min_sale_qty' => 3, 'max_sale_qty' => 12, 'qty_increments' => 3]);

        $this->initializeCart();
        $cart = $this->get(CartService::class);
        $cart->add($filterUid, 9); // 9 is a valid step (3×3), so the line starts at 9.

        $reason = null;
        try {
            $cart->add($filterUid, 6);
        } catch (CartException $e) {
            $reason = [$e->reason, $e->arguments[1] ?? null];
        }

        self::assertSame(
            ['quantity_max', 12],
            $reason,
            'add 6 more (9 + 6 > 12): refused with max'
        );
    }

    #[Test]
    public function updateOverMaxReducesToMax(): void
    {
        $filterUid = $this->productUid('DEMO-FILTER-04');
        $this->setProductLimits($filterUid, ['min_sale_qty' => 3, 'max_sale_qty' => 12, 'qty_increments' => 3]);

        $this->initializeCart();
        $cart = $this->get(CartService::class);
        $cart->add($filterUid, 1);

        $line = $this->firstLineUid();
        $cart->update([$line => 50]);

        self::assertSame(
            [12],
            $this->cartState()[0],
            'update to 50: reduced to max 12'
        );
    }

    #[Test]
    public function stockBelowMinimumRemovesLine(): void
    {
        $filterUid = $this->productUid('DEMO-FILTER-04');
        $this->setProductLimits($filterUid, ['min_sale_qty' => 3, 'max_sale_qty' => 12, 'qty_increments' => 3]);

        $this->initializeCart();
        $cart = $this->get(CartService::class);
        $cart->add($filterUid, 6); // valid quantity != min
        // notices are shown once: the cart page after adding consumes "added"
        self::assertSame([[6], ['added']], array_slice($this->cartState(), 0, 2));

        $this->setProductStock($filterUid, 2);

        $state = $this->cartState();
        self::assertSame(
            [[], ['line_below_minimum']],
            [$state[0], $state[1]],
            'stock 2 below minimum 3: line removed with notice'
        );
    }

    #[Test]
    public function variantUsesParentLimits(): void
    {
        $parentUid = $this->productUid('DEMO-BOHNEN');
        $variantUid = $this->productUid('DEMO-BOHNEN-250');
        $this->setProductLimits($parentUid, ['min_sale_qty' => 2, 'qty_increments' => 2]);

        $this->initializeCart();
        $this->get(CartService::class)->add($parentUid, 1, $variantUid);

        self::assertSame(
            [2],
            $this->cartState()[0],
            'variant: parent min 2 / steps 2 → 2'
        );
    }

    #[Test]
    public function variantOwnValuesOverrideParent(): void
    {
        $parentUid = $this->productUid('DEMO-BOHNEN');
        $variantUid = $this->productUid('DEMO-BOHNEN-250');
        $this->setProductLimits($parentUid, ['min_sale_qty' => 2, 'qty_increments' => 2]);
        $this->setProductLimits($variantUid, ['min_sale_qty' => 5, 'qty_increments' => 5]);

        $this->initializeCart();
        $cart = $this->get(CartService::class);
        $cart->add($parentUid, 1, $variantUid);

        $line = $this->firstLineUid();
        $cart->update([$line => 3]);

        self::assertSame(
            [5],
            $this->cartState()[0],
            'variant own values win (5)'
        );
    }

    private function initializeCart(): void
    {
        $this->get(CartSession::class)->initialize($this->frontendRequest('kasse'));
    }

    /**
     * @return array{0: int[], 1: string[], 2: string[]}
     */
    private function cartState(): array
    {
        $cartData = $this->get(CartService::class)->build(
            new PriceContext(),
            $this->site()->getDefaultLanguage()
        );

        return [
            array_map(static fn($line) => $line->quantity, $cartData->lines),
            array_map(static fn($notice) => $notice['key'], $cartData->notices),
            array_map(static fn($line) => $line->quantityStep . '/' . $line->maxQuantity, $cartData->lines),
        ];
    }

    private function firstLineUid(): int
    {
        $cartData = $this->get(CartService::class)->build(
            new PriceContext(),
            $this->site()->getDefaultLanguage()
        );

        return $cartData->lines[0]->uid;
    }

    private function setProductLimits(int $uid, array $fields): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->update('tx_wscommerce_domain_model_product', $fields, ['uid' => $uid]);
    }

    private function setProductStock(int $uid, int $stock): void
    {
        $this->setProductLimits($uid, ['stock' => $stock]);
    }
}