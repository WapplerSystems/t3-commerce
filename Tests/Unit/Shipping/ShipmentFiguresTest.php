<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Unit\Shipping;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Cart\View\CartLineView;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Shipping\Shipment;
use WapplerSystems\Commerce\Shipping\ShippingMethodRepository;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Shipment dimension calculation and shipping method limits:
 * weights, volumes, girths and chargeable weights are derived from the cart lines,
 * and shipping methods are selected and priced by those figures (weight/volume/divisor, flat rates, free shipping).
 */
final class ShipmentFiguresTest extends UnitTestCase
{
    /**
     * Builds a cart line view with the given dimensions and shippable flag,
     * mirroring the throwaway script's line factory.
     */
    private function line(string $weight, string $length, string $width, string $height, int $quantity, bool $shippable = true): CartLineView
    {
        return new CartLineView(
            uid: 1,
            linkProduct: 1,
            title: 'x',
            sku: 'x',
            image: null,
            variant: [],
            options: [],
            quantity: $quantity,
            maxQuantity: 99,
            unitPrice: '1',
            regularUnitPrice: '1',
            isReduced: false,
            rowTotal: '1',
            shippable: $shippable,
            weight: $weight,
            length: $length,
            width: $width,
            height: $height,
        );
    }

    #[Test]
    public function shipmentFiguresAreCalculatedFromDimensions(): void
    {
        // tank 80×60×120 cm, 25 kg; two filters 30×20×10, 2 kg each; a download (not shippable); a piece without dimensions 1 kg
        $s = Shipment::fromLines([
            $this->line('25', '80', '60', '120', 1),
            $this->line('2', '30', '20', '10', 2),
            $this->line('0', '0', '0', '0', 3, false),
            $this->line('1', '0', '0', '0', 1),
        ]);

        self::assertSame('30.0000', $s->weight(), 'weight');
        self::assertSame('0.588000', $s->volume(), 'volume m³ (0.576 + 2 × 0.006)');
        self::assertSame('120', $s->maxLength(), 'longest edge');
        self::assertSame('400.0000', $s->maxGirth(), 'girth 120 + 2 × (80 + 60)');
        self::assertSame('25', $s->maxPieceWeight(), 'heaviest piece');
        self::assertSame('120.2000', $s->chargeableWeight(5000), 'volumetric weight /5000: 115.2 + 2 × 2 (real > 1.2) + 1');
    }

    #[Test]
    public function parcelCarriesAndCostsByWeight(): void
    {
        $parcel = [
            'pickup' => 0,
            'max_weight' => '31.5',
            'max_length' => '120',
            'max_girth' => '300',
            'weight_rates' => "5 = 6.90\n31.5 = 14.90",
        ];

        $s = Shipment::fromLines([
            $this->line('25', '80', '60', '120', 1),
            $this->line('2', '30', '20', '10', 2),
            $this->line('0', '0', '0', '0', 3, false),
            $this->line('1', '0', '0', '0', 1),
        ]);

        self::assertFalse(ShippingMethodRepository::carries($parcel, $s), 'parcel: girth 400 > 300 → not offered');

        $small = Shipment::fromLines([
            $this->line('2', '30', '20', '10', 2),
        ]);

        self::assertTrue(ShippingMethodRepository::carries($parcel, $small), 'parcel: small shipment fits');
        self::assertSame('6.9000', (string)ShippingMethodRepository::cost($parcel, new Amount('50'), $small), 'parcel cost by weight 4 kg');

        $withDivisor = $parcel + ['volumetric_divisor' => 5000];
        $bulky = Shipment::fromLines([
            $this->line('1', '60', '50', '40', 1),
        ]);

        self::assertSame('14.9000', (string)ShippingMethodRepository::cost($withDivisor, new Amount('50'), $bulky), 'volumetric 24 kg instead of 1 kg → 14.90');
        self::assertSame('6.9000', (string)ShippingMethodRepository::cost($parcel, new Amount('50'), $bulky), 'without divisor real weight → 6.90');
        self::assertSame('14.9000', (string)ShippingMethodRepository::cost($parcel, new Amount('5'), '20'), 'old call with weight string');
    }

    #[Test]
    public function freightCarriesAndVolumeRates(): void
    {
        $freight = [
            'pickup' => 0,
            'max_volume' => '2.4',
            'volume_rates' => "0.5 = 89\n1,2 m³ = 129\n2.4 m3 = 189",
            'weight_rates' => "100 = 99\n1000 = 249",
        ];

        $s = Shipment::fromLines([
            $this->line('25', '80', '60', '120', 1),
            $this->line('2', '30', '20', '10', 2),
            $this->line('0', '0', '0', '0', 3, false),
            $this->line('1', '0', '0', '0', 1),
        ]);

        self::assertTrue(ShippingMethodRepository::carries($freight, $s), 'freight carries the tank');
        self::assertSame('129.0000', (string)ShippingMethodRepository::cost($freight, new Amount('50'), $s), 'freight: volume 0.588 → 129, weight 30 → 99: higher wins');

        $big = Shipment::fromLines([
            $this->line('25', '80', '60', '120', 5),
        ]);

        self::assertFalse(ShippingMethodRepository::carries($freight, $big), 'freight: 2.88 m³ > max 2.4 → not offered');
        self::assertSame(
            [['0.5', '89'], ['1.2', '129'], ['2.4', '189']],
            ShippingMethodRepository::parseRates("0.5 = 89\n1,2 m³ = 129\n2.4 m3 = 189", 'm3|m³'),
            'volume rates parse m³ / m3 / comma',
        );

        self::assertSame('0.0000', (string)ShippingMethodRepository::cost($freight + ['free_from' => '10'], new Amount('50'), $s), 'free from still wins');
        self::assertSame('7.5000', (string)ShippingMethodRepository::cost(['price' => '7.5'], new Amount('5'), $s), 'no rates: flat price');
    }

    #[Test]
    public function pieceWeightLimitAndNoLimits(): void
    {
        $s = Shipment::fromLines([
            $this->line('25', '80', '60', '120', 1),
        ]);

        self::assertFalse(ShippingMethodRepository::carries(['max_piece_weight' => '20'], $s), 'piece weight limit');

        $big = Shipment::fromLines([
            $this->line('25', '80', '60', '120', 5),
        ]);

        self::assertTrue(ShippingMethodRepository::carries([], $big), 'no limits: carries everything');
    }
}