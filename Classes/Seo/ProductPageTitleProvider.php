<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Seo;

use TYPO3\CMS\Core\PageTitle\AbstractPageTitleProvider;

/** Product title as page title on the detail page (registered in the site set before the core "record" provider). */
final class ProductPageTitleProvider extends AbstractPageTitleProvider
{
    public function setTitle(string $title): void
    {
        $this->title = $title;
    }
}
