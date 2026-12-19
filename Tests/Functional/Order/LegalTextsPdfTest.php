<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Order;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Order\LegalTextsPdf;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Legal texts for the order confirmation: one PDF per page, titled and named in the order language; a translated page
 * without translated content falls back to the default content; empty, hidden and access-restricted pages are left out.
 */
final class LegalTextsPdfTest extends CommerceTestCase
{
    #[Test]
    public function buildsOnePdfPerPageInTheOrderLanguage(): void
    {
        $pages = $this->getConnectionPool()->getConnectionForTable('pages');
        $content = $this->getConnectionPool()->getConnectionForTable('tt_content');
        foreach ([
            ['uid' => 9101, 'title' => 'AGB'],
            ['uid' => 9102, 'title' => 'Widerrufsbelehrung'],
            ['uid' => 9103, 'title' => 'Leer'],
            ['uid' => 9104, 'title' => 'Nur für Mitglieder', 'fe_group' => '1'],
            ['uid' => 9111, 'title' => 'Terms and conditions', 'sys_language_uid' => 1, 'l10n_parent' => 9101],
            ['uid' => 9112, 'title' => 'Cancellation policy', 'sys_language_uid' => 1, 'l10n_parent' => 9102],
        ] as $page) {
            $pages->insert('pages', $page + ['pid' => 0, 'doktype' => 1]);
        }
        $content->insert('tt_content', ['pid' => 9101, 'CType' => 'text', 'header' => 'AGB', 'bodytext' => '<p class="x">§ 1 Geltung</p>']);
        $content->insert('tt_content', ['pid' => 9101, 'CType' => 'text', 'sys_language_uid' => 1, 'header' => 'Terms', 'bodytext' => '<p>1 Scope</p>']);
        // the withdrawal policy has no translated content: English falls back to the German text
        $content->insert('tt_content', ['pid' => 9102, 'CType' => 'text', 'header' => 'Widerruf', 'bodytext' => 'Sie haben das Recht …']);
        $content->insert('tt_content', ['pid' => 9103, 'CType' => 'image', 'header' => 'Bild']);
        $content->insert('tt_content', ['pid' => 9104, 'CType' => 'text', 'bodytext' => 'geheim']);

        $legalTexts = $this->get(LegalTextsPdf::class);

        $german = $legalTexts->pdfs([9101, 9102, 9103, 9104, 9999], 0);
        self::assertSame(['AGB.pdf', 'Widerrufsbelehrung.pdf'], array_column($german, 'name'));
        self::assertStringStartsWith('%PDF', $german[0]['body']);

        $english = $legalTexts->pdfs([9101, 9102], 1);
        self::assertSame(['Terms-and-conditions.pdf', 'Cancellation-policy.pdf'], array_column($english, 'name'));
        self::assertStringStartsWith('%PDF', $english[1]['body'], 'fallback to the default content');
    }

    #[Test]
    public function fileNameKeepsLettersAndDigits(): void
    {
        self::assertSame('Conditions-générales-de-vente.pdf', LegalTextsPdf::fileName('Conditions générales de vente'));
        self::assertSame('document.pdf', LegalTextsPdf::fileName('§ – §'));
    }
}
