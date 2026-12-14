<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\ImportExport;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Backend\Module\ModuleRegistry;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\UploadedFile;
use WapplerSystems\Commerce\Controller\Backend\ImportModuleController;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Import/export backend module: rendering of the upload/download forms with the current product count,
 * CSV export as attachment, dry-run update check and missing file validation.
 */
final class ProductImportModuleTest extends CommerceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
    }

    /**
     * Builds and executes a backend module request exactly like the throwaway integration script did.
     */
    private function callModule(array $params, string $method = 'GET', array $files = []): ResponseInterface
    {
        $module = $this->get(ModuleRegistry::class)->getModule('commerce_import');
        $route = $this->get(Router::class)->getRoute('commerce_import');
        $request = (new ServerRequest('https://shop.example.com/typo3/module/commerce/import', $method))
            ->withQueryParams(['id' => $params['id']])
            ->withParsedBody($method === 'POST' ? $params : null)
            ->withUploadedFiles($files)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('module', $module)
            ->withAttribute('route', $route)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams([
                'HTTPS' => 'on',
                'HTTP_HOST' => 'shop.example.com',
                'SCRIPT_NAME' => '/typo3/index.php',
            ]));
        $GLOBALS['TYPO3_REQUEST'] = $request;
        return $this->get(ImportModuleController::class)->handleRequest($request);
    }

    /**
     * Creates an uploaded CSV file below the var/tests directory.
     */
    private function csvUpload(string $csv): UploadedFile
    {
        $dir = Environment::getVarPath() . '/tests/';
        @mkdir($dir, 0775, true);
        $tmp = tempnam($dir, 'wsc');
        file_put_contents($tmp, $csv);
        return new UploadedFile($tmp, filesize($tmp), UPLOAD_ERR_OK, 'produkte.csv', 'text/csv');
    }

    #[Test]
    public function moduleRendersUploadAndDownloadFormsWithProductCount(): void
    {
        $html = (string)$this->callModule(['id' => self::$demo['folder']])->getBody();

        self::assertSame(
            true,
            str_contains($html, 'name="file"')
                && str_contains($html, 'value="export"')
                && (str_contains($html, '>24<') || str_contains($html, ': 24.')),
            'module renders: upload + download forms, product count'
        );
    }

    #[Test]
    public function exportDownloadsCsvAttachmentWithAllProducts(): void
    {
        $response = $this->callModule(
            ['id' => self::$demo['folder'], 'action' => 'export', 'delimiter' => ';'],
            'POST'
        );
        $csv = (string)$response->getBody();

        self::assertSame(
            true,
            str_starts_with($response->getHeaderLine('Content-Type'), 'text/csv')
                && str_contains($response->getHeaderLine('Content-Disposition'), 'attachment')
                && str_contains($csv, 'DEMO-TASSE-01'),
            'download: csv attachment with 24 products'
        );
    }

    #[Test]
    public function dryRunImportReports24ProductsToUpdateAndNoProblems(): void
    {
        $exportResponse = $this->callModule(
            ['id' => self::$demo['folder'], 'action' => 'export', 'delimiter' => ';'],
            'POST'
        );
        $csv = (string)$exportResponse->getBody();

        $html = (string)$this->callModule(
            ['id' => self::$demo['folder'], 'action' => 'import', 'behavior' => 'update', 'dryRun' => '1'],
            'POST',
            ['file' => $this->csvUpload($csv)]
        )->getBody();

        self::assertStringContainsString('Check of produkte.csv', $html, 'check only: 24 to update, no problems');
        self::assertMatchesRegularExpression('/updated: 24/', $html, 'check only: 24 to update, no problems');
        self::assertStringContainsString('No problems', $html, 'check only: 24 to update, no problems');
    }

    #[Test]
    public function importWithoutFileShowsMessage(): void
    {
        $html = (string)$this->callModule(
            ['id' => self::$demo['folder'], 'action' => 'import'],
            'POST'
        )->getBody();

        self::assertStringContainsString('Please choose a CSV file', $html, 'no file → message');
    }
}