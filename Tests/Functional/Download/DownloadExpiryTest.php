<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Download;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Download\DownloadService;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Download expiry: validity starts either at release (default) or at the first download
 * (commerce.downloads.expiryStart = firstDownload). The test link has expiry_days = 7,
 * changed from the demo default of 30 and reset by the database snapshot.
 */
final class DownloadExpiryTest extends CommerceTestCase
{
    /** DownloadService with the site setting commerce.downloads.expiryStart = $mode (the service reads it from the site). */
    private function downloadServiceWithExpiryStart(string $mode): DownloadService
    {
        $this->changeSiteSettings(['downloads' => ['expiryStart' => $mode]]);
        return $this->get(DownloadService::class);
    }

    /**
     * Finds the free downloadable link of DEMO-REZEPTBUCH and sets its expiry_days to 7.
     */
    private function prepareDownloadableLink(): int
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_downloadablelink');
        $link = (int)$connection->select(
            ['uid'],
            'tx_wscommerce_domain_model_downloadablelink',
            [
                'product' => $this->productUid('DEMO-REZEPTBUCH'),
                'deleted' => 0,
                'price' => 0,
            ]
        )->fetchOne();
        $connection->update('tx_wscommerce_domain_model_downloadablelink', ['expiry_days' => 7], ['uid' => $link]);
        return $link;
    }

    /**
     * Places a real order for DEMO-REZEPTBUCH, releases the downloads and returns the
     * download row for the free link.
     */
    private function releaseDownload(int $link, DownloadService $service): array
    {
        $order = $this->placeOrder(['DEMO-REZEPTBUCH' => 1], 'CH', '', 'Rechnung');
        $service->release($order);
        $downloads = $service->findForOrder((int)$order['uid']);
        return array_values(array_filter($downloads, fn($r) => (int)$r['link'] === $link))[0];
    }

    #[Test]
    public function expiryStartsAtRelease(): void
    {
        $link = $this->prepareDownloadableLink();
        $service = $this->downloadServiceWithExpiryStart('release');
        $expected = (int)$GLOBALS['EXEC_TIME'] + 7 * 86400;
        $download = $this->releaseDownload($link, $service);

        self::assertSame(
            [true, 0],
            [abs((int)$download['expires_at'] - $expected) < 60, (int)$download['valid_days']],
            'release mode: expiry = release + 7 days (±60 s), no valid_days'
        );
        $first = (int)$download['expires_at'];
        self::assertSame('ok', $service->consume($download), 'release mode: download counts');
        self::assertSame(
            $first,
            (int)$service->findByUid((int)$download['uid'])['expires_at'],
            'release mode: download keeps the expiry'
        );
    }

    #[Test]
    public function expiryStartsAtFirstDownload(): void
    {
        $link = $this->prepareDownloadableLink();
        $service = $this->downloadServiceWithExpiryStart('firstDownload');
        $download = $this->releaseDownload($link, $service);

        self::assertSame(
            [0, 7],
            [(int)$download['expires_at'], (int)$download['valid_days']],
            'released: no expiry yet, 7 valid days'
        );
        self::assertSame('ok', $service->consume($download), 'first download counts');
        $expected = (int)$GLOBALS['EXEC_TIME'] + 7 * 86400;
        $download = $service->findByUid((int)$download['uid']);
        self::assertSame(
            true,
            abs((int)$download['expires_at'] - $expected) < 60,
            'expiry set at the first download (now + 7 days ±60 s)'
        );
        $first = (int)$download['expires_at'];
        $service->consume($download);
        self::assertSame(
            $first,
            (int)$service->findByUid((int)$download['uid'])['expires_at'],
            'second download keeps the expiry'
        );
    }
}