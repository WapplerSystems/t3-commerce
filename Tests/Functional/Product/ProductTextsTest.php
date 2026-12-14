<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Product;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\ImportExport\ProductExporter;
use WapplerSystems\Commerce\ImportExport\ProductImporter;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Seo\ProductStructuredData;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Product texts: short description and description (rich text), SEO title and description – through the CSV import
 * (also as translation), on the product view and in the structured data.
 */
final class ProductTextsTest extends CommerceTestCase
{
    protected function siteLanguages(): array
    {
        return [...parent::siteLanguages(), ['title' => 'English', 'enabled' => true, 'languageId' => 1, 'base' => '/en/', 'locale' => 'en_US.UTF-8', 'flag' => 'gb']];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
    }

    private function import(array $rows): void
    {
        $file = Environment::getVarPath() . '/texts.csv';
        $header = array_keys(array_merge(...$rows));
        $handle = fopen($file, 'w');
        fputcsv($handle, $header, ';', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(static fn(string $c) => $row[$c] ?? '', $header), ';', '"', '');
        }
        fclose($handle);
        $result = $this->get(ProductImporter::class)->import($file, self::$demo['folder']);
        self::assertSame([], $result->errors);
    }

    private function product(string $sku, int $language = 0): array
    {
        return $language === 0
            ? $this->row('tx_wscommerce_domain_model_product', ['sku' => $sku, 'sys_language_uid' => 0])
            : $this->row('tx_wscommerce_domain_model_product', ['l10n_parent' => $this->productUid($sku), 'sys_language_uid' => $language]);
    }

    #[Test]
    public function textsAreImportedTranslatedAndEmptied(): void
    {
        $this->import([
            ['sku' => 'DEMO-TASSE-01', 'short_description' => '<p>Kurz</p>', 'description' => '<p>Lang <b>und</b> ausführlich</p>', 'meta_title' => 'Tasse kaufen', 'meta_description' => 'Die Tasse'],
            ['sku' => 'DEMO-TASSE-01', 'language' => '1', 'title' => 'Espresso cup', 'short_description' => '<p>Short</p>', 'meta_title' => 'Buy the cup'],
        ]);
        $row = $this->product('DEMO-TASSE-01');
        self::assertSame(['<p>Kurz</p>', '<p>Lang <b>und</b> ausführlich</p>', 'Tasse kaufen', 'Die Tasse'], [$row['short_description'], $row['description'], $row['meta_title'], $row['meta_description']]);
        $translation = $this->product('DEMO-TASSE-01', 1);
        self::assertSame(['Espresso cup', '<p>Short</p>', 'Buy the cup'], [$translation['title'], $translation['short_description'], $translation['meta_title']]);

        $this->import([['sku' => 'DEMO-TASSE-01', 'meta_title' => '__EMPTY__', 'description' => '__EMPTY__']]);
        $row = $this->product('DEMO-TASSE-01');
        self::assertSame(['', '', '<p>Kurz</p>'], [$row['meta_title'], (string)$row['description'], $row['short_description']], 'emptied, the others kept');
    }

    #[Test]
    public function exportCarriesTheTexts(): void
    {
        $this->import([['sku' => 'DEMO-TASSE-01', 'short_description' => '<p>Kurz; mit Semikolon</p>', 'meta_description' => 'Meta']]);
        $stream = fopen('php://memory', 'w+');
        $this->get(ProductExporter::class)->export(self::$demo['folder'], $stream);
        rewind($stream);
        $csv = stream_get_contents($stream);
        $lines = array_map(static fn(string $l) => str_getcsv($l, ';', '"', ''), preg_split('/\r?\n/', ltrim($csv, "\xEF\xBB\xBF")));
        $header = $lines[0];
        $cup = array_values(array_filter($lines, static fn(array $l) => ($l[0] ?? '') === 'DEMO-TASSE-01' && ($l[array_search('language', $header, true)] ?? '') === '' && ($l[array_search('store', $header, true)] ?? '') === ''))[0];
        $cup = array_combine($header, $cup);
        self::assertSame(['<p>Kurz; mit Semikolon</p>', 'Meta'], [$cup['short_description'], $cup['meta_description']]);
    }

    #[Test]
    public function viewAndStructuredDataUseTheTexts(): void
    {
        $this->import([['sku' => 'DEMO-TASSE-01', 'short_description' => '<p>Klassische <strong>Tasse</strong> &amp; Untertasse</p>', 'description' => '<p>Lang</p>']]);
        $this->frontendRequest();
        $row = $this->get(CatalogRepository::class)->findByUid($this->productUid('DEMO-TASSE-01'));
        $detail = $this->get(ProductViewFactory::class)->detail($row, new PriceContext(), $this->site()->getDefaultLanguage());
        self::assertSame(['<p>Klassische <strong>Tasse</strong> &amp; Untertasse</p>', '<p>Lang</p>'], [$detail->product->shortDescription, $detail->product->description]);
        $data = $this->get(ProductStructuredData::class)->build($detail, self::BASE . 'p', 'CHF', self::BASE);
        self::assertSame('Klassische Tasse & Untertasse', $data['description'], 'plain text of the short description');
    }
}
