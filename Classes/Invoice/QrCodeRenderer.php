<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Invoice;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * QR code of the payment part as inline SVG (bacon/bacon-qr-code, shipped with the TYPO3 core): error correction M,
 * UTF-8, no quiet zone of its own (the layout keeps 5 mm), Swiss cross 7 × 7 mm in the middle of the 46 mm code.
 */
final class QrCodeRenderer
{
    public function svg(string $payload): string
    {
        $size = 460;
        $writer = new Writer(new ImageRenderer(new RendererStyle($size, 0), new SvgImageBackEnd()));
        $svg = $writer->writeString($payload, 'UTF-8', ErrorCorrectionLevel::M());
        $svg = (string)preg_replace('/^<\?xml[^>]*>\s*/', '', $svg);
        // Swiss cross: 7 mm of 46 mm, white border, black square, white cross
        $unit = $size / 46;
        $c = $size / 2;
        $square = 7 * $unit;
        $inner = 6 * $unit;
        $arm = 3.9 * $unit;
        $thick = 1.2 * $unit;
        $cross = sprintf(
            '<rect x="%1$.2f" y="%1$.2f" width="%2$.2f" height="%2$.2f" fill="#fff"/>'
            . '<rect x="%3$.2f" y="%3$.2f" width="%4$.2f" height="%4$.2f" fill="#000"/>'
            . '<rect x="%5$.2f" y="%6$.2f" width="%7$.2f" height="%8$.2f" fill="#fff"/>'
            . '<rect x="%6$.2f" y="%5$.2f" width="%8$.2f" height="%7$.2f" fill="#fff"/>',
            $c - $square / 2, $square, $c - $inner / 2, $inner,
            $c - $arm / 2, $c - $thick / 2, $arm, $thick
        );
        return (string)preg_replace('#</svg>\s*$#', $cross . '</svg>', $svg);
    }
}
