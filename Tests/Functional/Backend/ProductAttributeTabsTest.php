<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Backend;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Attribute\AttributeSetRepository;
use WapplerSystems\Commerce\Backend\Form\ProductAttributeFields;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Attribute groups become tabs in the product form – except a group named like a tab the form already has ("General"
 * / "Allgemein" next to the form's own "General"): its fields go into that tab, no second tab of the same name. The
 * label is compared in the editor's language and in English. (The test instance has no core language packs, so the
 * German case uses a tab of ws_commerce.)
 */
final class ProductAttributeTabsTest extends CommerceTestCase
{
    private const SHOWITEM = '--div--;core.form.tabs:general, title, description, '
        . '--div--;LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:product.tab.media, images';

    /** @return array{set: int, fields: array<string, list<int>>} groups of a new set: Medien, General, Pflege */
    private function setWithGroups(): array
    {
        $pool = $this->getConnectionPool();
        $pool->getConnectionForTable('tx_wscommerce_domain_model_attributeset')
            ->insert('tx_wscommerce_domain_model_attributeset', ['pid' => self::$demo['folder'], 'title' => 'Tabs']);
        $set = (int)$pool->getConnectionForTable('tx_wscommerce_domain_model_attributeset')->lastInsertId();
        $attribute = $pool->getConnectionForTable('tx_wscommerce_domain_model_attribute');
        $group = $pool->getConnectionForTable('tx_wscommerce_domain_model_attributegroup');
        $mm = $pool->getConnectionForTable('tx_wscommerce_attributegroup_attribute_mm');
        $fields = [];
        foreach (['Medien' => 'tabs_material', 'General' => 'tabs_origin', 'Pflege' => 'tabs_care'] as $index => $code) {
            $title = $index;
            $attribute->insert('tx_wscommerce_domain_model_attribute', ['pid' => self::$demo['folder'], 'code' => $code, 'label' => ucfirst($code), 'frontend_input' => 'text']);
            $attributeUid = (int)$attribute->lastInsertId();
            $group->insert('tx_wscommerce_domain_model_attributegroup', ['pid' => self::$demo['folder'], 'title' => $title, 'attribute_set' => $set, 'attributes' => 1, 'sorting' => count($fields) + 1]);
            $mm->insert('tx_wscommerce_attributegroup_attribute_mm', ['uid_local' => (int)$group->lastInsertId(), 'uid_foreign' => $attributeUid, 'sorting' => 1]);
            $fields[$title] = [$attributeUid];
        }
        // the repositories keep what they loaded (the demo data loaded them already)
        $this->get(AttributeDefinitionRepository::class)->reset();
        $this->get(AttributeSetRepository::class)->reset();
        return ['set' => $set, 'fields' => $fields];
    }

    private function showitem(int $set): string
    {
        $result = $this->get(ProductAttributeFields::class)->addData([
            'tableName' => 'tx_wscommerce_domain_model_product',
            'databaseRow' => ['uid' => 'NEW1', 'sys_language_uid' => 0, 'attribute_set' => $set, 'product_type' => 'simple'],
            'recordTypeValue' => '0',
            'processedTca' => ['columns' => [], 'types' => ['0' => ['showitem' => self::SHOWITEM]]],
        ]);
        return (string)$result['processedTca']['types']['0']['showitem'];
    }

    #[Test]
    public function aGroupNamedLikeAnExistingTabGoesIntoIt(): void
    {
        // German editor: "Medien" is the German label of the media tab, "General" the English one of the first tab
        $this->backendUser('de');
        $set = $this->setWithGroups();
        $showitem = $this->showitem($set['set']);
        [$media, $general, $care] = [$set['fields']['Medien'][0], $set['fields']['General'][0], $set['fields']['Pflege'][0]];

        $tabs = array_map(static fn(string $tab) => rtrim(trim($tab), ','), array_values(array_filter(explode('--div--;', $showitem))));
        self::assertCount(3, $tabs, 'General (+ group "General"), Pflege, media (+ group "Medien"): ' . $showitem);
        self::assertSame('core.form.tabs:general, title, description, tx_wscattr_' . $general, $tabs[0]);
        self::assertSame('Pflege, tx_wscattr_' . $care, $tabs[1]);
        self::assertSame('LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:product.tab.media, images, tx_wscattr_' . $media, $tabs[2]);
    }
}
