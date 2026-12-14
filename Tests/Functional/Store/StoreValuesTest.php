<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Store;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Store\StoreScope;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;
use WapplerSystems\Commerce\Value\Exception\ValueValidationFailedException;
use WapplerSystems\Commerce\Value\ValueNormalizer;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * Attribute values per store (site): fallback order, options, validation, copy, context store.
 */
final class StoreValuesTest extends CommerceTestCase
{
    private function attributeUid(string $code): int
    {
        return (int)$this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute')
            ->executeQuery(
                'SELECT uid FROM tx_wscommerce_domain_model_attribute WHERE code = ? AND deleted = 0 AND sys_language_uid = 0',
                [$code]
            )->fetchOne();
    }

    private function optionUids(string $attributeCode): array
    {
        $attributeUid = $this->attributeUid($attributeCode);
        return array_map(
            'intval',
            $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attributeoption')
                ->executeQuery(
                    'SELECT uid FROM tx_wscommerce_domain_model_attributeoption WHERE attribute = ? AND deleted = 0 AND sys_language_uid = 0 ORDER BY sorting',
                    [$attributeUid]
                )->fetchFirstColumn()
        );
    }

    private function makeProduct(): int
    {
        $template = $this->row('tx_wscommerce_domain_model_product', ['sku' => 'DEMO-TASSE-01', 'sys_language_uid' => 0]);
        unset($template['uid']);
        $sku = 'SV-' . bin2hex(random_bytes(2));
        $template['sku'] = $sku;
        $template['slug'] = '/' . strtolower($sku);
        $template['hidden'] = 1;
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product');
        $connection->insert('tx_wscommerce_domain_model_product', $template);
        return (int)$connection->lastInsertId();
    }

    private function setSiteScoped(): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute');
        $connection->update('tx_wscommerce_domain_model_attribute', ['is_site_scoped' => 1], ['uid' => $this->attributeUid('material')]);
        $connection->update('tx_wscommerce_domain_model_attribute', ['is_site_scoped' => 1], ['uid' => $this->attributeUid('herkunft')]);
    }

    private function valueRepository(): ValueRepository
    {
        $pool = $this->getConnectionPool();
        return new ValueRepository(
            $pool,
            new AttributeDefinitionRepository($pool),
            new ValueNormalizer(),
            $this->get(Context::class)
        );
    }

    #[Test]
    public function storeValueFallbackAndTranslation(): void
    {
        $this->setSiteScoped();
        $material = $this->attributeUid('material');
        $options = $this->optionUids('herkunft');
        $repo = $this->valueRepository();
        $p = $this->makeProduct();

        $repo->save($p, ['material' => 'Porzellan', 'herkunft' => [$options[0], $options[1]], 'gewicht_g' => 250]);
        $repo->save($p, ['material' => 'porcelain'], 1);
        $repo->save($p, ['material' => 'Steingut', 'herkunft' => [$options[2]]], 0, 'other');

        $m = fn(string $site, int $lang = 0) => $repo->findForProduct($p, $lang, $site)[$material] ?? null;

        self::assertSame('Porzellan', $m(''), 'general, default language');
        self::assertSame('Steingut', $m('other'), 'store other, default language: store value');
        self::assertSame('porcelain', $m('other', 1), 'store other, English: translation beats store value in another language');
        self::assertSame('Porzellan', $m('main'), 'store main: general');

        $repo->save($p, ['material' => 'stoneware'], 1, 'other');
        self::assertSame('stoneware', $m('other', 1), 'store other, English: own store translation');
        self::assertSame('porcelain', $m('', 1), 'general English unchanged');
    }

    #[Test]
    public function storeOptionValuesAndGlobalAttribute(): void
    {
        $this->setSiteScoped();
        $material = $this->attributeUid('material');
        $herkunft = $this->attributeUid('herkunft');
        $gewicht = $this->attributeUid('gewicht_g');
        $options = $this->optionUids('herkunft');
        $repo = $this->valueRepository();
        $p = $this->makeProduct();

        $repo->save($p, ['material' => 'Porzellan', 'herkunft' => [$options[0], $options[1]], 'gewicht_g' => 250]);
        $repo->save($p, ['material' => 'Steingut', 'herkunft' => [$options[2]]], 0, 'other');

        $h = fn(string $site) => $repo->findForProduct($p, 0, $site)[$herkunft] ?? null;

        self::assertSame([$options[2]], $h('other'), 'options: store selection replaces the general one');
        self::assertSame([$options[0], $options[1]], $h('main'), 'options: general elsewhere');
        self::assertSame(250, $repo->findForProduct($p, 0, 'other')[$gewicht] ?? null, 'global attribute: same everywhere');
    }

    #[Test]
    public function storeValueForNonSiteScopedAttributeIsRefused(): void
    {
        $this->setSiteScoped();
        $options = $this->optionUids('herkunft');
        $repo = $this->valueRepository();
        $p = $this->makeProduct();

        $repo->save($p, ['material' => 'Porzellan', 'herkunft' => [$options[0], $options[1]], 'gewicht_g' => 250]);

        $err = null;
        try {
            $repo->save($p, ['gewicht_g' => 300], 0, 'other');
        } catch (ValueValidationFailedException $e) {
            $err = array_key_first($e->errors) . ':' . $e->errors[array_key_first($e->errors)]->reason;
        }

        self::assertSame('gewicht_g:not_site_scoped', $err, 'store value for an attribute without "value per store" refused');
    }

    #[Test]
    public function storeScopeContextImplicitAndGeneral(): void
    {
        $this->setSiteScoped();
        $material = $this->attributeUid('material');
        $options = $this->optionUids('herkunft');
        $repo = $this->valueRepository();
        $p = $this->makeProduct();

        $repo->save($p, ['material' => 'Porzellan', 'herkunft' => [$options[0], $options[1]], 'gewicht_g' => 250]);
        $repo->save($p, ['material' => 'Steingut'], 0, 'other');

        $ctx = $this->get(Context::class);

        self::assertSame(
            'Steingut',
            StoreScope::with($ctx, 'other', 0, fn() => $repo->findForProduct($p)[$material] ?? null),
            'implicit current store (context)'
        );
        self::assertSame('Porzellan', $repo->findForProduct($p)[$material] ?? null, 'no store in context: general');
    }

    #[Test]
    public function copyProductKeepsStoreValues(): void
    {
        $this->setSiteScoped();
        $material = $this->attributeUid('material');
        $herkunft = $this->attributeUid('herkunft');
        $options = $this->optionUids('herkunft');
        $repo = $this->valueRepository();
        $p = $this->makeProduct();

        $repo->save($p, ['material' => 'Porzellan', 'herkunft' => [$options[0], $options[1]], 'gewicht_g' => 250]);
        $repo->save($p, ['material' => 'porcelain'], 1);
        $repo->save($p, ['material' => 'Steingut', 'herkunft' => [$options[2]]], 0, 'other');
        $repo->save($p, ['material' => 'stoneware'], 1, 'other');

        $copy = $this->makeProduct();
        $repo->copyProduct($p, $copy);

        self::assertSame(
            ['Steingut', 'stoneware', [$options[2]]],
            [
                $repo->findForProduct($copy, 0, 'other')[$material] ?? null,
                $repo->findForProduct($copy, 1, 'other')[$material] ?? null,
                $repo->findForProduct($copy, 0, 'other')[$herkunft] ?? null,
            ],
            'copy keeps store values'
        );
    }

    #[Test]
    public function removingStoreValueFallsBackToGeneral(): void
    {
        $this->setSiteScoped();
        $material = $this->attributeUid('material');
        $herkunft = $this->attributeUid('herkunft');
        $options = $this->optionUids('herkunft');
        $repo = $this->valueRepository();
        $p = $this->makeProduct();

        $repo->save($p, ['material' => 'Porzellan', 'herkunft' => [$options[0], $options[1]], 'gewicht_g' => 250]);
        $repo->save($p, ['material' => 'Steingut', 'herkunft' => [$options[2]]], 0, 'other');

        $repo->save($p, ['material' => null, 'herkunft' => []], 0, 'other');

        $m = fn(string $site, int $lang = 0) => $repo->findForProduct($p, $lang, $site)[$material] ?? null;
        $h = fn(string $site) => $repo->findForProduct($p, 0, $site)[$herkunft] ?? null;

        self::assertSame(
            ['Porzellan', [$options[0], $options[1]]],
            [$m('other'), $h('other')],
            'removing store value falls back'
        );
        self::assertSame(
            ['Porzellan', [$options[0], $options[1]]],
            [$m(''), $h('')],
            'general values untouched by store removal'
        );
    }
}