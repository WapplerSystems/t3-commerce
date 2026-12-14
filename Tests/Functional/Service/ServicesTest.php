<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Attribute\AttributeSetRepository;
use WapplerSystems\Commerce\Product\Exception\ProductAccessDeniedException;
use WapplerSystems\Commerce\Product\Exception\ProductNotFoundException;
use WapplerSystems\Commerce\Product\ProductValueService;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;
use WapplerSystems\Commerce\Value\Exception\ValueValidationFailedException;
use WapplerSystems\Commerce\Value\ValueHistoryRepository;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * Integration tests for ProductValueService and the attribute DataHandler hook:
 * saving values with history, events and sys_log, validation rules,
 * product/translation/access errors, attribute code and type change restrictions,
 * and orphan cleanup when attributes are removed.
 */
final class ServicesTest extends CommerceTestCase
{
    private ProductValueService $service;
    private array $events = [];

    private int $productUid;
    private int $groupUid = 0;
    private int $setUid;
    private int $defaultAttrUid;
    private int $material;
    private int $gewicht;
    private int $extra;
    private int $farben;
    private int $optionA;
    private int $optionB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        $this->createAttributeFixtures();
        $this->resetRepositories();

        $this->events = [];
        $dispatcher = new class($this->events) implements EventDispatcherInterface {
            public function __construct(private array &$events) {}
            public function dispatch(object $event): object
            {
                $this->events[] = $event;
                return $event;
            }
        };

        $this->service = new ProductValueService(
            $this->get(ValueRepository::class),
            $this->get(ValueHistoryRepository::class),
            $this->get(AttributeDefinitionRepository::class),
            $this->get(AttributeSetRepository::class),
            $this->get(ConnectionPool::class),
            $this->get(CacheManager::class),
            $dispatcher,
            $this->get(Context::class)
        );
    }

    /**
     * Creates four attributes (one required, one decimal, one text, one multiselect with two options),
     * a new attribute set containing a default demo attribute plus the new ones, and assigns it to a demo product.
     */
    private function createAttributeFixtures(): void
    {
        $folder = self::$demo['folder'];
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute');

        $defaultAttr = $connection->select(['uid'], 'tx_wscommerce_domain_model_attribute', ['code' => 'farbe', 'sys_language_uid' => 0])->fetchAssociative();
        $this->defaultAttrUid = $defaultAttr ? (int)$defaultAttr['uid'] : 0;

        $data = [
            'tx_wscommerce_domain_model_attribute' => [
                'NEW1' => ['pid' => $folder, 'code' => 'vs_material', 'label' => 'vs_material', 'frontend_input' => 'text', 'is_required' => 1],
                'NEW2' => ['pid' => $folder, 'code' => 'vs_gewicht', 'label' => 'vs_gewicht', 'frontend_input' => 'decimal'],
                'NEW3' => ['pid' => $folder, 'code' => 'vs_extra', 'label' => 'vs_extra', 'frontend_input' => 'text'],
                'NEW4' => ['pid' => $folder, 'code' => 'vs_farben', 'label' => 'vs_farben', 'frontend_input' => 'multiselect', 'options' => 'NEWo1,NEWo2'],
            ],
            'tx_wscommerce_domain_model_attributeoption' => [
                'NEWo1' => ['pid' => $folder, 'label' => 'A'],
                'NEWo2' => ['pid' => $folder, 'label' => 'B'],
            ],
        ];
        $dh = $this->get(DataHandler::class);
        $dh->start($data, []);
        $dh->process_datamap();

        $this->material = (int)$dh->substNEWwithIDs['NEW1'];
        $this->gewicht = (int)$dh->substNEWwithIDs['NEW2'];
        $this->extra = (int)$dh->substNEWwithIDs['NEW3'];
        $this->farben = (int)$dh->substNEWwithIDs['NEW4'];
        $this->optionA = (int)$dh->substNEWwithIDs['NEWo1'];
        $this->optionB = (int)$dh->substNEWwithIDs['NEWo2'];

        // an attribute set with one group holding the attributes (the set's groups are inline children)
        $setData = [
            'tx_wscommerce_domain_model_attributeset' => [
                'NEWSET' => ['pid' => $folder, 'title' => 'Test Set', 'groups' => 'NEWGROUP'],
            ],
            'tx_wscommerce_domain_model_attributegroup' => [
                'NEWGROUP' => ['pid' => $folder, 'title' => 'General', 'attributes' => implode(',', [$this->defaultAttrUid, $this->material, $this->gewicht, $this->farben])],
            ],
        ];
        $dh = $this->get(DataHandler::class);
        $dh->start($setData, []);
        $dh->process_datamap();
        self::assertSame([], $dh->errorLog);
        $this->setUid = (int)$dh->substNEWwithIDs['NEWSET'];
        $this->groupUid = (int)$dh->substNEWwithIDs['NEWGROUP'];

        // a product without attribute values or history (the script's product 1): T-SIMPLE of Fixtures/product_types.csv
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/product_types.csv');
        $this->productUid = $this->productUid('T-SIMPLE');
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->update('tx_wscommerce_domain_model_product', ['pid' => $folder], ['uid' => $this->productUid]);
        $productConnection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product');
        $productConnection->update('tx_wscommerce_domain_model_product', ['attribute_set' => $this->setUid], ['uid' => $this->productUid]);
    }

    /** The values the product has at this point of the old script: Polyamid, 0.85 kg, both colours. */
    private function seedValues(): void
    {
        $this->get(ValueRepository::class)->save($this->productUid, ['vs_material' => 'Polyamid', 'vs_gewicht' => '0.85', 'vs_farben' => [$this->optionA, $this->optionB]]);
        $this->resetRepositories();
    }

    private function resetRepositories(): void
    {
        $this->get(AttributeDefinitionRepository::class)->reset();
        $this->get(AttributeSetRepository::class)->reset();
    }

    /**
     * @return array<string, string>
     */
    private function validationReasons(callable $fn): array
    {
        try {
            $fn();
            return ['no exception'];
        } catch (ValueValidationFailedException $e) {
            $r = array_map(static fn($x) => $x->reason, $e->errors);
            ksort($r);
            return $r;
        }
    }

    #[Test]
    public function attributeSetContainsCreatedAttributes(): void
    {
        $expected = [$this->defaultAttrUid, $this->material, $this->gewicht, $this->farben];
        self::assertSame($expected, $this->get(AttributeSetRepository::class)->getAttributeUids($this->setUid), 'set 1 attributes');
    }

    #[Test]
    public function saveThroughServiceWritesValuesTouchesProductWritesHistoryAndLogAndDispatchesEvent(): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product');
        $connection->update('tx_wscommerce_domain_model_product', ['tstamp' => 1], ['uid' => $this->productUid]);

        $changes = $this->service->save($this->productUid, [
            'vs_material' => 'Polyamid',
            'vs_gewicht' => '0.85',
            'vs_farben' => [$this->optionA, $this->optionB],
        ]);
        self::assertSame([$this->material, $this->gewicht, $this->farben], array_keys($changes), 'changes');

        $row = $connection->select(['tstamp'], 'tx_wscommerce_domain_model_product', ['uid' => $this->productUid])->fetchAssociative();
        self::assertSame(true, $row['tstamp'] > 1, 'product tstamp touched');

        $history = $this->get(ValueHistoryRepository::class)->findForProduct($this->productUid);
        self::assertSame(3, count($history), 'history rows');
        self::assertSame(
            ['vs_material', null, 'Polyamid', true],
            [
                $history[2]['attribute_code'] ?? null,
                array_key_exists('old', $history[2]) ? $history[2]['old'] : 'x',
                $history[2]['new'] ?? null,
                $history[2]['userid'] > 0,
            ],
            'history entry'
        );

        self::assertSame(
            [1, $this->productUid, [$this->material, $this->gewicht, $this->farben]],
            [count($this->events), $this->events[0]->product, array_keys($this->events[0]->changes)],
            'event dispatched'
        );

        $log = $this->getConnectionPool()->getConnectionForTable('sys_log')->executeQuery(
            "SELECT details, log_data FROM sys_log WHERE tablename='tx_wscommerce_domain_model_product' AND recuid=" . $this->productUid . " ORDER BY uid DESC LIMIT 1"
        )->fetchAssociative();
        self::assertSame(true, str_contains($log['details'] ?? '', 'Attribute values of product'), 'sys_log written');
        self::assertSame(true, str_contains($log['log_data'] ?? '', 'vs_material, vs_gewicht, vs_farben'), 'sys_log lists codes');
    }

    #[Test]
    public function noOpSaveDoesNotChangeOrDispatch(): void
    {
        $this->service->save($this->productUid, [
            'vs_material' => 'Polyamid',
            'vs_gewicht' => '0.85',
            'vs_farben' => [$this->optionA, $this->optionB],
        ]);
        $this->events = [];

        $changes = $this->service->save($this->productUid, ['vs_gewicht' => 0.85]);
        self::assertSame([], $changes, 'no-op save: no changes');
        self::assertSame(0, count($this->events), 'no-op save: no event');
        self::assertSame(3, count($this->get(ValueHistoryRepository::class)->findForProduct($this->productUid)), 'no-op save: no history');
    }

    #[Test]
    public function validationRulesReportErrorsTogether(): void
    {
        $this->seedValues();
        $reasons = $this->validationReasons(function () {
            $this->service->save($this->productUid, ['vs_extra' => 'x', 'vs_material' => '', 'vs_gewicht' => 'abc']);
        });
        ksort($reasons);
        self::assertSame(
            ['vs_extra' => 'not_in_set', 'vs_gewicht' => 'not_numeric', 'vs_material' => 'required'],
            $reasons,
            'not_in_set + required + type error'
        );

        $reasons = $this->validationReasons(function () {
            $this->service->save($this->productUid, ['vs_material' => null], 1);
        });
        ksort($reasons);
        self::assertSame(['vs_material' => 'not_translatable'], $reasons, 'required may be translated away (lang 1 n/a for non-translatable → type rule)');

        $this->get(ValueRepository::class)->save($this->productUid, ['vs_extra' => 'Altlast']);
        $changes = $this->service->save($this->productUid, ['vs_extra' => null]);
        self::assertSame([$this->extra], array_keys($changes), 'removing a value outside the set is allowed');
        self::assertSame([], $this->service->findMissingRequired($this->productUid), 'nothing missing');

        $this->get(ValueRepository::class)->save($this->productUid, ['vs_material' => null]);
        self::assertSame([$this->material], $this->service->findMissingRequired($this->productUid), 'findMissingRequired');
        $this->get(ValueRepository::class)->save($this->productUid, ['vs_material' => 'Polyamid']);
    }

    #[Test]
    public function productErrorsThrowProperExceptions(): void
    {
        try {
            $this->service->save(999999, ['vs_material' => 'x']);
            self::assertSame(false, true, 'missing product throws');
        } catch (ProductNotFoundException) {
            self::assertSame(true, true, 'missing product throws');
        }

        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product');
        $connection->insert('tx_wscommerce_domain_model_product', [
            'pid' => self::$demo['folder'],
            'title' => 'vs translation',
            'sys_language_uid' => 1,
            'l10n_parent' => $this->productUid,
            'sku' => 'x',
        ]);
        $tUid = (int)$connection->lastInsertId();

        try {
            $this->service->save($tUid, ['vs_material' => 'x']);
            self::assertSame(false, true, 'translation uid throws');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(true, str_contains($e->getMessage(), 'default-language uid ' . $this->productUid), 'translation uid throws with hint');
        }
        $connection->delete('tx_wscommerce_domain_model_product', ['uid' => $tUid]);
    }

    #[Test]
    public function accessControlScenarios(): void
    {
        $adminUser = $GLOBALS['BE_USER'];
        $userConnection = $this->getConnectionPool()->getConnectionForTable('be_users');
        $createdUserUids = [];

        $userConnection->insert('be_users', ['username' => 'vs_test_editor_' . time(), 'password' => 'x', 'admin' => 0, 'pid' => 0]);
        $editorUid = (int)$userConnection->lastInsertId();
        $createdUserUids[] = $editorUid;
        $editor = new BackendUserAuthentication();
        $editor->setBeUserByUid($editorUid);
        $editor->fetchGroupData();
        $editor->workspace = 0;
        $GLOBALS['BE_USER'] = $editor;

        try {
            $this->service->save($this->productUid, ['vs_gewicht' => 1]);
            self::assertSame(false, true, 'editor without rights denied');
        } catch (ProductAccessDeniedException $e) {
            self::assertSame(true, str_contains($e->getMessage(), 'table'), 'editor without rights denied');
        }

        $groupConnection = $this->getConnectionPool()->getConnectionForTable('be_groups');
        $groupConnection->insert('be_groups', [
            'title' => 'vs_test_group',
            'tables_modify' => 'tx_wscommerce_domain_model_product',
            'tables_select' => 'tx_wscommerce_domain_model_product',
            'db_mountpoints' => (string)self::$demo['folder'],
            'pid' => 0,
        ]);
        $groupUid = (int)$groupConnection->lastInsertId();

        $mkEditor = function () use ($userConnection, $groupUid, &$createdUserUids): BackendUserAuthentication {
            $userConnection->insert('be_users', [
                'username' => 'vs_test_editor_' . count($createdUserUids) . '_' . time(),
                'password' => 'x',
                'usergroup' => (string)$groupUid,
                'pid' => 0,
            ]);
            $uid = (int)$userConnection->lastInsertId();
            $createdUserUids[] = $uid;
            $e = new BackendUserAuthentication();
            $e->setBeUserByUid($uid);
            $e->fetchGroupData();
            $e->workspace = 0;
            return $e;
        };

        $GLOBALS['BE_USER'] = $mkEditor();
        try {
            $this->service->save($this->productUid, ['vs_gewicht' => 1]);
            self::assertSame(false, true, 'editor without page permission denied');
        } catch (ProductAccessDeniedException $e) {
            self::assertSame(true, str_contains($e->getMessage(), 'page'), 'editor without page permission denied');
        }

        $pagesConnection = $this->getConnectionPool()->getConnectionForTable('pages');
        $pagesConnection->update('pages', ['perms_everybody' => 17], ['uid' => self::$demo['folder']]);

        $GLOBALS['BE_USER'] = $mkEditor();
        $changes = $this->service->save($this->productUid, ['vs_gewicht' => 2]);
        self::assertSame([$this->gewicht], array_keys($changes), 'editor with page permission allowed');
        $history = $this->get(ValueHistoryRepository::class)->findForProduct($this->productUid, 1);
        self::assertSame($GLOBALS['BE_USER']->user['uid'], $history[0]['userid'], 'history records editor');
        $this->service->save($this->productUid, ['vs_gewicht' => '0.85']);

        $pagesConnection->update('pages', ['perms_everybody' => 0], ['uid' => self::$demo['folder']]);
        $groupConnection->delete('be_groups', ['uid' => $groupUid]);
        foreach ($createdUserUids as $tu) {
            $userConnection->delete('be_users', ['uid' => $tu]);
        }

        $GLOBALS['BE_USER'] = null;
        try {
            $this->service->save($this->productUid, ['vs_gewicht' => 1]);
            self::assertSame(false, true, 'no user denied');
        } catch (ProductAccessDeniedException) {
            self::assertSame(true, true, 'no user denied');
        }

        $GLOBALS['BE_USER'] = $adminUser;
        $adminUser->workspace = 1;
        try {
            $this->service->save($this->productUid, ['vs_gewicht' => 1]);
            self::assertSame(false, true, 'workspace denied');
        } catch (ProductAccessDeniedException) {
            self::assertSame(true, true, 'workspace denied');
        }
        $adminUser->workspace = 0;

        $value = $this->get(ValueRepository::class)->findForProduct($this->productUid)[$this->gewicht];
        self::assertSame('0.85', $value, 'value unchanged after denials');
    }

    #[Test]
    public function attributeDataHandlerRules(): void
    {
        $this->seedValues();
        // Duplicate code gets suffix after eval lower/trim.
        $dh = $this->get(DataHandler::class);
        $dh->start(['tx_wscommerce_domain_model_attribute' => ['NEW9' => ['pid' => self::$demo['folder'], 'code' => 'VS_Material ', 'label' => 'dup', 'frontend_input' => 'text']]], []);
        $dh->process_datamap();
        $dupUid = (int)$dh->substNEWwithIDs['NEW9'];
        $code = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute')
            ->select(['code'], 'tx_wscommerce_domain_model_attribute', ['uid' => $dupUid])->fetchOne();
        self::assertSame('vs_material_1', $code, 'new duplicate code gets suffix (after eval lower/trim)');
        $errorMessages = array_filter($dh->errorLog, static fn($m) => str_contains($m, 'already in use'));
        self::assertSame(true, count($errorMessages) > 0 || str_contains(implode('', $dh->errorLog), 'vs_material'), 'duplicate reported');
        $this->resetRepositories();

        // Code change to taken code refused, rest saved.
        $dh = $this->get(DataHandler::class);
        $dh->start(['tx_wscommerce_domain_model_attribute' => [$this->gewicht => ['code' => 'vs_material', 'label' => 'Gewicht neu']]], []);
        $dh->process_datamap();
        $row = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute')
            ->select(['code', 'label'], 'tx_wscommerce_domain_model_attribute', ['uid' => $this->gewicht])->fetchAssociative();
        self::assertSame(['vs_gewicht', 'Gewicht neu'], [$row['code'], $row['label']], 'code change to taken code refused, rest saved');
        $this->resetRepositories();

        // Type change with values refused.
        $dh = $this->get(DataHandler::class);
        $dh->start(['tx_wscommerce_domain_model_attribute' => [$this->gewicht => ['frontend_input' => 'text']]], []);
        $dh->process_datamap();
        $frontendInput = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute')
            ->select(['frontend_input'], 'tx_wscommerce_domain_model_attribute', ['uid' => $this->gewicht])->fetchOne();
        self::assertSame('decimal', $frontendInput, 'type change with values refused');
        $this->resetRepositories();

        // Type change without values allowed (unit change, then extra to number).
        $dh = $this->get(DataHandler::class);
        $dh->start(['tx_wscommerce_domain_model_attribute' => [$this->gewicht => ['frontend_input' => 'decimal', 'unit' => 'kg']]], []);
        $dh->process_datamap();
        $dh = $this->get(DataHandler::class);
        $dh->start(['tx_wscommerce_domain_model_attribute' => [$this->extra => ['frontend_input' => 'number']]], []);
        $dh->process_datamap();
        $frontendInputExtra = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute')
            ->select(['frontend_input'], 'tx_wscommerce_domain_model_attribute', ['uid' => $this->extra])->fetchOne();
        self::assertSame('number', $frontendInputExtra, 'type change without values allowed');
        $this->resetRepositories();

        // Multiselect -> select refused with 2 options chosen.
        $this->service->save($this->productUid, ['vs_farben' => [$this->optionA, $this->optionB]]);
        $dh = $this->get(DataHandler::class);
        $dh->start(['tx_wscommerce_domain_model_attribute' => [$this->farben => ['frontend_input' => 'select']]], []);
        $dh->process_datamap();
        $frontendInputFarben = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute')
            ->select(['frontend_input'], 'tx_wscommerce_domain_model_attribute', ['uid' => $this->farben])->fetchOne();
        self::assertSame('multiselect', $frontendInputFarben, 'multiselect → select refused with 2 options chosen');
        $this->resetRepositories();

        // Change product value to one option, then allow select.
        $this->get(ValueRepository::class)->save($this->productUid, ['vs_farben' => [$this->optionA]]);
        $dh = $this->get(DataHandler::class);
        $dh->start(['tx_wscommerce_domain_model_attribute' => [$this->farben => ['frontend_input' => 'select']]], []);
        $dh->process_datamap();
        $frontendInputFarben = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute')
            ->select(['frontend_input'], 'tx_wscommerce_domain_model_attribute', ['uid' => $this->farben])->fetchOne();
        self::assertSame('select', $frontendInputFarben, 'multiselect → select allowed with 1 option');
        $this->resetRepositories();
    }

    #[Test]
    public function removeOrphansCleansValuesAndSet(): void
    {
        $this->service->save($this->productUid, [
            'vs_material' => 'Polyamid',
            'vs_gewicht' => '0.85',
            'vs_farben' => [$this->optionA, $this->optionB],
        ]);

        $attrConnection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute');
        $attrConnection->executeStatement(
            'DELETE FROM tx_wscommerce_domain_model_attribute WHERE uid IN (?, ?, ?, ?)',
            [$this->material, $this->gewicht, $this->extra, $this->farben]
        );
        $optionConnection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attributeoption');
        $optionConnection->executeStatement(
            'DELETE FROM tx_wscommerce_domain_model_attributeoption WHERE uid IN (?, ?)',
            [$this->optionA, $this->optionB]
        );

        $historyConnection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_value_history');
        $historyConnection->delete('tx_wscommerce_value_history', ['product' => $this->productUid]);
        $logConnection = $this->getConnectionPool()->getConnectionForTable('sys_log');
        $logConnection->executeStatement(
            "DELETE FROM sys_log WHERE tablename='tx_wscommerce_domain_model_product' AND details LIKE 'Attribute values of product%'"
        );

        // the group keeps only the demo attribute (mm relation through the DataHandler, as in the script)
        $dh = $this->get(DataHandler::class);
        $dh->start(['tx_wscommerce_domain_model_attributegroup' => [$this->groupUid => ['attributes' => (string)$this->defaultAttrUid]]], []);
        $dh->process_datamap();
        $productConnection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product');
        $productConnection->update('tx_wscommerce_domain_model_product', ['attribute_set' => 0], ['uid' => $this->productUid]);

        $this->get(ValueRepository::class)->removeOrphans();
        $this->resetRepositories();

        $values = $this->get(ValueRepository::class)->findForProduct($this->productUid);
        self::assertSame([], $values, 'clean: values');
        $setAttributes = $this->get(AttributeSetRepository::class)->getAttributeUids($this->setUid);
        self::assertSame([$this->defaultAttrUid], $setAttributes, 'clean: set');
    }
}