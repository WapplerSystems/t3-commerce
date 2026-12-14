<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Attribute;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Attribute\AttributeSetEditor;
use WapplerSystems\Commerce\Attribute\AttributeSetRepository;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Attribute set editor: loading the demo equipment set, creating copies based on it, restructuring/renaming groups,
 * pool handling after removing attributes/groups, and deletion protection for sets that are in use.
 */
final class AttributeSetTest extends CommerceTestCase
{
    private AttributeSetEditor $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();

        $pool = $this->getConnectionPool();
        $this->editor = new AttributeSetEditor($pool, new AttributeSetRepository($pool));
    }

    private function equipmentSetUid(): int
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attributeset');
        $uid = $connection->select(
            ['uid'],
            'tx_wscommerce_domain_model_attributeset',
            ['pid' => self::$demo['folder'], 'title' => 'Zubehör'],
            [],
            [],
            1
        )->fetchOne();

        if ($uid === false) {
            throw new \RuntimeException('Demo equipment attribute set not found');
        }

        return (int)$uid;
    }

    private function attributeUid(string $code, string $label): int
    {
        foreach ($this->editor->attributes() as $attribute) {
            if (($attribute['code'] ?? '') === $code || ($attribute['label'] ?? $attribute['title'] ?? '') === $label) {
                return (int)$attribute['uid'];
            }
        }

        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute');
        $uid = $connection->select(['uid'], 'tx_wscommerce_domain_model_attribute', ['title' => $label])->fetchOne();

        if ($uid !== false) {
            return (int)$uid;
        }

        throw new \RuntimeException('Attribute not found: ' . $code . ' / ' . $label);
    }

    #[Test]
    public function loadDemoSetAndAttributePool(): void
    {
        $baseUid = $this->equipmentSetUid();
        $base = $this->editor->load($baseUid);

        self::assertSame(
            ['Allgemein', 'Eigenschaften', 'Variante'],
            array_map(static fn(array $group): string => $group['title'], $base['groups']),
            'load: groups of the demo set'
        );

        self::assertSame(
            [
                $this->attributeUid('material', 'Material'),
                $this->attributeUid('gewicht_g', 'Gewicht'),
                $this->attributeUid('markteinfuehrung', 'Markteinführung'),
            ],
            array_map(static fn(array $attribute): int => $attribute['uid'], $base['groups'][0]['attributes']),
            'load: attributes in order'
        );

        $productsCount = $base['groups'][0]['attributes'][0]['products'] ?? 0;
        self::assertSame(true, $productsCount > 0, 'load: products with values counted');

        self::assertSame(
            count($this->editor->attributes()),
            count($base['pool']) + array_sum(array_map(static fn(array $group): int => count($group['attributes']), $base['groups'])),
            'pool has the others'
        );
    }

    #[Test]
    public function createBasedOnCopiesGroupsAndAttributes(): void
    {
        $baseUid = $this->equipmentSetUid();
        $pid = (int)$this->row('tx_wscommerce_domain_model_attributeset', ['uid' => $baseUid])['pid'];
        $base = $this->editor->load($baseUid);

        $result = $this->editor->create($pid, 'Test-Set based on', $baseUid, 'Allgemein');
        self::assertSame(true, $result['uid'] > 0, 'create based on: ' . implode('|', $result['errors']));

        $copy = $this->editor->load($result['uid']);

        self::assertSame(
            array_map(
                static fn(array $group): array => [
                    $group['title'],
                    array_map(static fn(array $attribute): int => $attribute['uid'], $group['attributes']),
                ],
                $base['groups']
            ),
            array_map(
                static fn(array $group): array => [
                    $group['title'],
                    array_map(static fn(array $attribute): int => $attribute['uid'], $group['attributes']),
                ],
                $copy['groups']
            ),
            'copied groups and attributes'
        );

        self::assertSame(
            [],
            array_intersect(array_column($copy['groups'], 'uid'), array_column($base['groups'], 'uid')),
            'copy has its own groups'
        );
    }

    #[Test]
    public function saveRestructuresGroupsAndPoolsRemovedAttributes(): void
    {
        $baseUid = $this->equipmentSetUid();
        $pid = (int)$this->row('tx_wscommerce_domain_model_attributeset', ['uid' => $baseUid])['pid'];

        $result = $this->editor->create($pid, 'Test-Set based on', $baseUid, 'Allgemein');
        $set = $result['uid'];
        $copy = $this->editor->load($set);
        $groups = $copy['groups'];

        $inhalt = $this->attributeUid('inhalt_ml', 'Inhalt');
        $spuelmaschinenfest = $this->attributeUid('spuelmaschinenfest', 'Spülmaschinenfest');
        $gewicht = $this->attributeUid('gewicht_g', 'Gewicht');
        $material = $this->attributeUid('material', 'Material');
        $markteinfuehrung = $this->attributeUid('markteinfuehrung', 'Markteinführung');
        $farbe = $this->attributeUid('farbe', 'Farbe');

        $errors = $this->editor->save($set, 'Test-Set neu', [
            ['uid' => $groups[1]['uid'], 'title' => 'Eigenschaften', 'attributes' => [$inhalt, $spuelmaschinenfest]],
            ['uid' => $groups[0]['uid'], 'title' => 'Basis', 'attributes' => [$gewicht, $material, $inhalt]],
            ['uid' => 0, 'title' => 'Termine', 'attributes' => [$markteinfuehrung, 999999]],
        ]);

        self::assertSame([], $errors, 'save: no errors ' . implode('|', $errors));

        $after = $this->editor->load($set);

        self::assertSame('Test-Set neu', $after['title'], 'save: title');

        self::assertSame(
            [
                ['Eigenschaften', [$inhalt, $spuelmaschinenfest]],
                ['Basis', [$gewicht, $material]],
                ['Termine', [$markteinfuehrung]],
            ],
            array_map(
                static fn(array $group): array => [
                    $group['title'],
                    array_map(static fn(array $attribute): int => $attribute['uid'], $group['attributes']),
                ],
                $after['groups']
            ),
            'save: structure'
        );

        $removedGroup = $this->row('tx_wscommerce_domain_model_attributegroup', ['uid' => $groups[2]['uid']]);
        self::assertSame(1, (int)$removedGroup['deleted'], 'save: removed group deleted');

        self::assertSame(
            true,
            in_array($farbe, array_column($after['pool'], 'uid'), true),
            'save: farbe back in the pool'
        );

        $repository = new AttributeSetRepository($this->getConnectionPool());
        self::assertSame(
            [$inhalt, $spuelmaschinenfest, $gewicht, $material, $markteinfuehrung],
            $repository->getAttributeUids($set),
            'repository sees the new order'
        );

        self::assertSame(
            ['Allgemein', 'Eigenschaften', 'Variante'],
            array_map(static fn(array $group): string => $group['title'], $this->editor->load($baseUid)['groups']),
            'base set untouched'
        );
    }

    #[Test]
    public function deleteOfSetInUseIsRefusedAndUnusedSetDeletesAndEmptySetCreation(): void
    {
        $baseUid = $this->equipmentSetUid();
        $pid = (int)$this->row('tx_wscommerce_domain_model_attributeset', ['uid' => $baseUid])['pid'];

        self::assertSame(['in_use'], $this->editor->delete($baseUid), 'delete of a set in use refused');

        $result = $this->editor->create($pid, 'Test-Set based on', $baseUid, 'Allgemein');
        $set = $result['uid'];

        self::assertSame([], $this->editor->delete($set), 'delete unused');
        self::assertSame(null, $this->editor->load($set), 'deleted');

        $empty = $this->editor->create($pid, '', 0, 'Allgemein');
        self::assertSame(
            ['Allgemein'],
            array_map(static fn(array $group): string => $group['title'], $this->editor->load($empty['uid'])['groups'] ?? []),
            'new empty set gets one group'
        );
    }
}