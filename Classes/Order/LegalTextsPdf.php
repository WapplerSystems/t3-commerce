<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order;

use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use WapplerSystems\Commerce\Invoice\ZugferdPdfGenerator;

/**
 * The shop's legal texts (terms, withdrawal policy …) as PDF files for the order confirmation: § 312f BGB / Art. 246a
 * EGBGB want them on a durable medium, a link to a page that can change later is not enough. One PDF per page, built
 * from the page's text elements (header + body text) in the order language, falling back to the default language when
 * the page has no translated content.
 */
#[Autoconfigure(public: true)]
final readonly class LegalTextsPdf
{
    /** content elements that carry legal text; others (images, plugins) are left out */
    private const TEXT_TYPES = ['text', 'textpic', 'textmedia', 'header', 'bullets', 'table'];

    public function __construct(private ConnectionPool $connectionPool) {}

    /**
     * @param list<int> $pages page uids (default language)
     * @return list<array{body: string, name: string}>
     */
    public function pdfs(array $pages, int $language): array
    {
        $files = [];
        foreach ($pages as $page) {
            $title = $this->title($page, $language);
            $elements = $this->elements($page, $language) ?: ($language > 0 ? $this->elements($page, 0) : []);
            if ($title === null || $elements === []) {
                continue;
            }
            $files[] = ['body' => $this->render($title, $elements), 'name' => self::fileName($title)];
        }
        return $files;
    }

    /** Page title in the language, null if the page is missing, hidden or restricted. */
    private function title(int $page, int $language): ?string
    {
        $builder = $this->connectionPool->getQueryBuilderForTable('pages');
        $rows = $builder->select('uid', 'title', 'sys_language_uid', 'fe_group')
            ->from('pages')
            ->where($builder->expr()->or(
                $builder->expr()->eq('uid', $builder->createNamedParameter($page, Connection::PARAM_INT)),
                $builder->expr()->and(
                    $builder->expr()->eq('l10n_parent', $builder->createNamedParameter($page, Connection::PARAM_INT)),
                    $builder->expr()->eq('sys_language_uid', $builder->createNamedParameter($language, Connection::PARAM_INT)),
                ),
            ))
            ->executeQuery()->fetchAllAssociative();
        $default = null;
        foreach ($rows as $row) {
            if (!self::isPublic($row)) {
                continue;
            }
            if ((int)$row['sys_language_uid'] === $language && $language > 0) {
                return (string)$row['title'];
            }
            if ((int)$row['uid'] === $page) {
                $default = (string)$row['title'];
            }
        }
        return $default;
    }

    /** @return list<array{header: string, bodytext: string}> */
    private function elements(int $page, int $language): array
    {
        $builder = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $rows = $builder->select('header', 'header_layout', 'bodytext', 'fe_group')
            ->from('tt_content')
            ->where(
                $builder->expr()->eq('pid', $builder->createNamedParameter($page, Connection::PARAM_INT)),
                $builder->expr()->in('sys_language_uid', $builder->createNamedParameter([$language, -1], Connection::PARAM_INT_ARRAY)),
                $builder->expr()->in('CType', $builder->createNamedParameter(self::TEXT_TYPES, Connection::PARAM_STR_ARRAY)),
            )
            ->orderBy('colPos')->addOrderBy('sorting')
            ->executeQuery()->fetchAllAssociative();
        $elements = [];
        foreach ($rows as $row) {
            if (!self::isPublic($row)) {
                continue;
            }
            $elements[] = [
                'header' => (string)$row['header_layout'] === '100' ? '' : (string)$row['header'],
                'bodytext' => (string)$row['bodytext'],
            ];
        }
        return $elements;
    }

    /** @param list<array{header: string, bodytext: string}> $elements */
    private function render(string $title, array $elements): string
    {
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
            . 'body{font-family:"Liberation Sans",sans-serif;font-size:10pt;line-height:1.45;color:#111}'
            . 'h1{font-size:16pt;margin:0 0 12pt}h2{font-size:12pt;margin:14pt 0 6pt}'
            . 'table{border-collapse:collapse}td,th{border:1px solid #999;padding:3pt 5pt;vertical-align:top}'
            . '</style></head><body><h1>' . htmlspecialchars($title) . '</h1>';
        foreach ($elements as $element) {
            if ($element['header'] !== '' && $element['header'] !== $title) {
                $html .= '<h2>' . htmlspecialchars($element['header']) . '</h2>';
            }
            $html .= self::body($element['bodytext']);
        }
        $dompdf = ZugferdPdfGenerator::dompdf();
        $dompdf->loadHtml($html . '</body></html>', 'UTF-8');
        $dompdf->render();
        $dompdf->addInfo('Title', $title);
        return (string)$dompdf->output();
    }

    /**
     * RTE body text reduced to structure: paragraphs, lists, tables, emphasis. Links lose their target (t3:// URLs
     * mean nothing in a PDF, the text stays), everything else is dropped. Plain text (no tags) keeps its line breaks.
     */
    private static function body(string $bodytext): string
    {
        if ($bodytext === strip_tags($bodytext)) {
            return '<p>' . nl2br(htmlspecialchars($bodytext)) . '</p>';
        }
        $html = strip_tags($bodytext, '<p><br><ul><ol><li><strong><b><em><i><u><h2><h3><h4><h5><h6><table><thead><tbody><tr><th><td><blockquote>');
        // no attributes (style, class, on…) from the editor content
        return (string)preg_replace('/<([a-z0-9]+)\s[^>]*>/i', '<$1>', $html);
    }

    /** @param array<string, mixed> $row */
    private static function isPublic(array $row): bool
    {
        $group = trim((string)($row['fe_group'] ?? ''));
        return $group === '' || $group === '0';
    }

    /** "Widerrufsbelehrung" → Widerrufsbelehrung.pdf, "Terms and conditions" → Terms-and-conditions.pdf */
    public static function fileName(string $title): string
    {
        $name = trim((string)preg_replace('/[^\p{L}\p{N}]+/u', '-', $title), '-');
        return ($name !== '' ? $name : 'document') . '.pdf';
    }
}
