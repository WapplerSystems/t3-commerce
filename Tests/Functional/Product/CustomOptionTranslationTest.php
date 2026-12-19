<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Product;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspect;
use WapplerSystems\Commerce\Product\CustomOptionRepository;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Custom options in a translation: a translated value points to the translated option (custom_option), the
 * repository matches values to their option by the default record – the dropdown keeps its values, in the
 * language of the page.
 */
final class CustomOptionTranslationTest extends CommerceTestCase
{
    private const OPTION = 'tx_wscommerce_domain_model_customoption';
    private const VALUE = 'tx_wscommerce_domain_model_customoptionvalue';

    protected function siteLanguages(): array
    {
        return [
            ['title' => 'Deutsch', 'enabled' => true, 'languageId' => 0, 'base' => '/', 'locale' => 'de_DE.UTF-8', 'flag' => 'de'],
            ['title' => 'English', 'enabled' => true, 'languageId' => 1, 'base' => '/en/', 'locale' => 'en_GB.UTF-8', 'flag' => 'gb'],
        ];
    }

    #[Test]
    public function translatedValuesStayWithTheirOption(): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable(self::OPTION);
        $option = $connection->select(['*'], self::OPTION, ['input_type' => 'dropdown', 'sys_language_uid' => 0, 'deleted' => 0])->fetchAssociative();
        self::assertNotFalse($option, 'demo has a dropdown option');
        $values = $connection->select(['*'], self::VALUE, ['custom_option' => $option['uid'], 'sys_language_uid' => 0, 'deleted' => 0])->fetchAllAssociative();
        self::assertNotSame([], $values);

        // translations as the DataHandler creates them: the value's parent field holds the translated option
        $translatedOption = array_diff_key($option, ['uid' => 1]);
        $connection->insert(self::OPTION, ['sys_language_uid' => 1, 'l10n_parent' => $option['uid'], 'title' => 'Logo print'] + $translatedOption);
        $translatedUid = (int)$connection->lastInsertId();
        foreach ($values as $value) {
            $connection->insert(self::VALUE, ['sys_language_uid' => 1, 'l10n_parent' => $value['uid'], 'custom_option' => $translatedUid, 'title' => 'EN ' . $value['title']] + array_diff_key($value, ['uid' => 1]));
        }

        $this->get(Context::class)->setAspect('language', new LanguageAspect(1, 1, LanguageAspect::OVERLAYS_ON));
        $options = array_column($this->get(CustomOptionRepository::class)->findForProduct((int)$option['product']), null, 'uid');
        $found = $options[(int)$option['uid']] ?? null;
        self::assertNotNull($found, 'the option, under the uid of the default record');
        self::assertSame('Logo print', $found['title']);
        self::assertSame(
            array_map(static fn(array $v) => 'EN ' . $v['title'], $values),
            array_column($found['values'], 'title'),
            'all values, translated'
        );
    }
}
