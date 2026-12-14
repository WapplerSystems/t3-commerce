<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Shipping;

use WapplerSystems\Commerce\Cart\View\CartLineView;

/**
 * What has to be shipped: the shippable cart lines as pieces with weight (kg) and dimensions (cm). Pieces without
 * dimensions count with weight only – their size cannot exclude a method and adds no volume.
 *
 * Girth as parcel carriers define it: longest edge + 2 × the other two edges. Volumetric weight per piece:
 * length × width × height / divisor (cm³/kg, e.g. 5000).
 */
final readonly class Shipment
{
    /** @param list<array{weight: string, length: string, width: string, height: string, quantity: int}> $pieces */
    public function __construct(public array $pieces = []) {}

    /** @param list<CartLineView> $lines */
    public static function fromLines(array $lines): self
    {
        $pieces = [];
        foreach ($lines as $line) {
            if (!$line->shippable) {
                continue;
            }
            $pieces[] = [
                'weight' => self::number($line->weight),
                'length' => self::number($line->length),
                'width' => self::number($line->width),
                'height' => self::number($line->height),
                'quantity' => $line->quantity,
            ];
        }
        return new self($pieces);
    }

    /** No shippable piece (e.g. all of them ship for free under a cart rule). */
    public function isEmpty(): bool
    {
        return $this->pieces === [];
    }

    /** Total weight in kg. */
    public function weight(): string
    {
        $sum = '0';
        foreach ($this->pieces as $piece) {
            $sum = bcadd($sum, bcmul($piece['weight'], (string)$piece['quantity'], 4), 4);
        }
        return $sum;
    }

    /** Weight for the rates: per piece the higher of real and volumetric weight; $divisor 0 = real weight. */
    public function chargeableWeight(int $divisor): string
    {
        if ($divisor <= 0) {
            return $this->weight();
        }
        $sum = '0';
        foreach ($this->pieces as $piece) {
            $volumetric = bcdiv(bcmul(bcmul($piece['length'], $piece['width'], 4), $piece['height'], 4), (string)$divisor, 4);
            $weight = bccomp($volumetric, $piece['weight'], 4) > 0 ? $volumetric : $piece['weight'];
            $sum = bcadd($sum, bcmul($weight, (string)$piece['quantity'], 4), 4);
        }
        return $sum;
    }

    /** Total volume in m³. */
    public function volume(): string
    {
        $sum = '0';
        foreach ($this->pieces as $piece) {
            $sum = bcadd($sum, bcmul(bcmul(bcmul($piece['length'], $piece['width'], 6), $piece['height'], 6), (string)$piece['quantity'], 6), 6);
        }
        return bcdiv($sum, '1000000', 6);
    }

    /** Heaviest single piece in kg. */
    public function maxPieceWeight(): string
    {
        return array_reduce($this->pieces, static fn(string $max, array $p) => bccomp($p['weight'], $max, 4) > 0 ? $p['weight'] : $max, '0');
    }

    /** Longest edge of any piece in cm. */
    public function maxLength(): string
    {
        return array_reduce($this->pieces, static fn(string $max, array $p) => bccomp(self::edges($p)[0], $max, 4) > 0 ? self::edges($p)[0] : $max, '0');
    }

    /** Largest girth (longest edge + 2 × the others) of any piece in cm. */
    public function maxGirth(): string
    {
        $max = '0';
        foreach ($this->pieces as $piece) {
            [$a, $b, $c] = self::edges($piece);
            $girth = bcadd($a, bcmul('2', bcadd($b, $c, 4), 4), 4);
            $max = bccomp($girth, $max, 4) > 0 ? $girth : $max;
        }
        return $max;
    }

    /** @return array{0: string, 1: string, 2: string} edges, longest first */
    private static function edges(array $piece): array
    {
        $edges = [$piece['length'], $piece['width'], $piece['height']];
        usort($edges, static fn(string $x, string $y) => bccomp($y, $x, 4));
        return $edges;
    }

    private static function number(string $value): string
    {
        $value = str_replace(',', '.', trim($value));
        return is_numeric($value) && (float)$value > 0 ? $value : '0';
    }
}
