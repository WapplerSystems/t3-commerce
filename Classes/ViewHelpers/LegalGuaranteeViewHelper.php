<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ViewHelpers;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;
use WapplerSystems\Commerce\Store\StoreSettings;

/**
 * Harmonised notice on the legal guarantee (Implementing Regulation (EU) 2025/1960, from 27 September 2026): null when
 * switched off (commerce.legalGuarantee.enabled), else the image of the page's language – the official notice in that
 * language (commerce.legalGuarantee.imagePath with {language}), English when there is none.
 *
 *     <f:variable name="guarantee" value="{commerce:legalGuarantee()}" />
 *     <f:if condition="{guarantee}"><img src="{f:uri.resource(path: guarantee.image)}" … /></f:if>
 */
final class LegalGuaranteeViewHelper extends AbstractViewHelper
{
    public const DEFAULT_PATH = 'EXT:ws_commerce/Resources/Public/Images/LegalGuarantee/{language}.jpg';

    /** @return array{image: string, language: string}|null */
    public function render(): ?array
    {
        $request = $this->renderingContext->hasAttribute(ServerRequestInterface::class)
            ? $this->renderingContext->getAttribute(ServerRequestInterface::class)
            : null;
        $site = $request?->getAttribute('site');
        if (!$site instanceof Site) {
            return null;
        }
        $language = $request->getAttribute('language');
        $settings = StoreSettings::of($site, $language instanceof SiteLanguage ? $language->getLanguageId() : null);
        if (!(bool)$settings->get('commerce.legalGuarantee.enabled', false)) {
            return null;
        }
        $pattern = trim((string)$settings->get('commerce.legalGuarantee.imagePath', '')) ?: self::DEFAULT_PATH;
        $code = $language instanceof SiteLanguage ? strtolower($language->getLocale()->getLanguageCode()) : 'en';
        foreach ([$code, 'en'] as $candidate) {
            $path = str_replace('{language}', $candidate, $pattern);
            if (is_file(GeneralUtility::getFileAbsFileName($path))) {
                // product page: short hint at the buy box (compact, default) or an own section with the notice (full)
                $display = (string)$settings->get('commerce.legalGuarantee.productDisplay', 'compact') === 'full' ? 'full' : 'compact';
                return ['image' => $path, 'language' => $candidate, 'display' => $display];
            }
        }
        return null;
    }
}
