<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Catalog;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Catalog\CategoryPages;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * The page of a category is the page whose product list/search is limited to exactly this category. A plugin with
 * several categories is the fallback, one without categories (search page) or a hidden one does not count.
 */
final class CategoryPagesTest extends CommerceTestCase
{
    #[Test]
    public function pluginWithExactlyOneCategoryDefinesTheCategoryPage(): void
    {
        $pages = $this->getConnectionPool()->getConnectionForTable('pages');
        $content = $this->getConnectionPool()->getConnectionForTable('tt_content');
        foreach ([9001 => 'Shared', 9002 => 'Exact', 9003 => 'Search', 9004 => 'Hidden plugin'] as $uid => $title) {
            $pages->insert('pages', ['uid' => $uid, 'pid' => 0, 'title' => $title, 'doktype' => 1, 'sorting' => $uid]);
        }
        $plugin = static fn(int $page, string $categories, string $cType = 'wscommerce_productsearch', int $hidden = 0) => [
            'pid' => $page, 'CType' => $cType, 'hidden' => $hidden,
            'pi_flexform' => '<?xml version="1.0" encoding="utf-8"?><T3FlexForms><data><sheet index="sDEF"><language index="lDEF">'
                . '<field index="settings.categories"><value index="vDEF">' . $categories . '</value></field>'
                . '</language></sheet></data></T3FlexForms>',
        ];
        $content->insert('tt_content', $plugin(9001, '901,902'));
        $content->insert('tt_content', $plugin(9002, '902', 'wscommerce_productlist'));
        $content->insert('tt_content', $plugin(9003, ''));
        $content->insert('tt_content', $plugin(9004, '904', hidden: 1));

        $categoryPages = $this->get(CategoryPages::class);

        self::assertSame(9002, $categoryPages->pageOf(902), 'own page wins over a shared one');
        self::assertSame(9001, $categoryPages->pageOf(901), 'shared page as fallback');
        self::assertSame(0, $categoryPages->pageOf(904), 'hidden plugin');
        self::assertSame(902, $categoryPages->categoryOf(9002));
        self::assertSame(0, $categoryPages->categoryOf(9001), 'a shared page is not dedicated to one category');
        self::assertSame(0, $categoryPages->categoryOf(9003));
    }
}
