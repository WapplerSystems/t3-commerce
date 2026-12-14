<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Backend;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\Form\FormDataCompiler;
use TYPO3\CMS\Backend\Form\FormDataGroup\TcaDatabaseRecord;
use TYPO3\CMS\Backend\Form\NodeFactory;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Backend condition editor (rule-conditions.js): the form element renders both editors,
 * carries the stored tree in the hidden field, offers cart/product attributes and choices,
 * supplies German labels and registers the required JS/CSS assets.
 */
final class ConditionEditorTest extends CommerceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser('de'); // labels are checked in German
    }

    /**
     * Returns a condition tree with a product attribute check, using the actual
     * attribute uid of the boolean "spuelmaschinenfest" attribute from the demo catalog.
     */
    private function conditionsTree(): array
    {
        $attributeUid = $this->attributeUid('spuelmaschinenfest');
        return [
            'type' => 'group',
            'aggregator' => 'any',
            'value' => true,
            'conditions' => [
                ['type' => 'cart', 'attribute' => 'subtotal', 'operator' => '>=', 'value' => '100'],
                [
                    'type' => 'found',
                    'value' => true,
                    'aggregator' => 'all',
                    'conditions' => [
                        ['type' => 'product', 'attribute' => 'attr:' . $attributeUid, 'operator' => '==', 'value' => '1'],
                    ],
                ],
            ],
        ];
    }

    /**
     * Looks up an attribute uid by its code (demo catalog uses the keys as code).
     */
    private function attributeUid(string $code): int
    {
        $table = 'tx_wscommerce_domain_model_attribute';
        return (int)$this->getConnectionPool()->getConnectionForTable($table)
            ->select(['uid'], $table, ['code' => $code])->fetchOne();
    }

    /**
     * Inserts a price rule with the given conditions and renders the TCA record edit form.
     *
     * @return array{uid: int, html: string, matches: array, result: array}
     */
    private function renderRuleEditor(array $tree): array
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_pricerule');
        $connection->insert('tx_wscommerce_domain_model_pricerule', [
            'pid' => self::$demo['folder'],
            'title' => 'Editor <b>Test</b>',
            'rule_type' => 'cart',
            'action_type' => 'percent',
            'discount' => '5',
            'conditions' => json_encode($tree, JSON_UNESCAPED_SLASHES),
            'actions' => '[]',
        ]);
        $uid = (int)$connection->lastInsertId();

        $request = (new ServerRequest(self::BASE . 'typo3/'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams([
                'HTTPS' => 'on',
                'HTTP_HOST' => parse_url(self::BASE, PHP_URL_HOST),
                'SCRIPT_NAME' => '/typo3/index.php',
            ]))
            ->withAttribute('route', $this->get(Router::class)->getRoute('record_edit'));
        $GLOBALS['TYPO3_REQUEST'] = $request;

        $form = $this->get(FormDataCompiler::class)->compile([
            'request' => $request,
            'tableName' => 'tx_wscommerce_domain_model_pricerule',
            'vanillaUid' => $uid,
            'command' => 'edit',
        ], $this->get(TcaDatabaseRecord::class));
        $form['renderType'] = 'formWrapContainer'; // outerWrapContainer is deprecated since v14.2
        $result = $this->get(NodeFactory::class)->create($form)->render();
        $html = $result['html'];

        preg_match_all(
            '/<div class="form-control-wrap" data-wsc-conditions="" data-mode="(\w+)" data-options="([^"]*)" data-labels="([^"]*)"><input type="hidden" data-wsc-conditions-value="" name="([^"]+)" value="([^"]*)"/',
            $html,
            $matches,
            PREG_SET_ORDER
        );

        return ['uid' => $uid, 'html' => $html, 'matches' => $matches, 'result' => $result];
    }

    #[Test]
    public function rendersBothEditorsWithStoredConditionsAndFieldNames(): void
    {
        $tree = $this->conditionsTree();
        $rendered = $this->renderRuleEditor($tree);
        $uid = $rendered['uid'];
        $matches = $rendered['matches'];

        self::assertSame(
            ['actions', 'cart'],
            array_map(static fn(array $m) => $m[1], $matches),
            'two editors rendered (actions, conditions)'
        );

        $byMode = array_column($matches, null, 1);
        $value = json_decode(html_entity_decode($byMode['cart'][5]), true);
        self::assertSame($tree, $value, 'conditions value = stored tree');
        self::assertSame('', $byMode['actions'][5], 'actions value empty');
        self::assertSame(
            [
                "data[tx_wscommerce_domain_model_pricerule][$uid][conditions]",
                "data[tx_wscommerce_domain_model_pricerule][$uid][actions]",
            ],
            [$byMode['cart'][4], $byMode['actions'][4]],
            'field names'
        );
    }

    #[Test]
    public function cartAttributesContainExpectedChoices(): void
    {
        $rendered = $this->renderRuleEditor($this->conditionsTree());
        $byMode = array_column($rendered['matches'], null, 1);
        $opt = json_decode(html_entity_decode($byMode['cart'][2]), true);

        self::assertSame(
            ['subtotal', 'qty', 'weight', 'country', 'zip', 'shipping_method', 'payment_method', 'customer_orders', 'customer_revenue'],
            array_column($opt['cartAttributes'], 'value'),
            'cart attributes'
        );

        $countryChoices = array_values(array_filter($opt['cartAttributes'], static fn(array $a) => $a['value'] === 'country'))[0]['choices'];
        self::assertTrue(
            in_array(['value' => 'CH', 'label' => 'Schweiz'], $countryChoices, true),
            'countries incl. Schweiz'
        );

        $shippingChoices = array_values(array_filter($opt['cartAttributes'], static fn(array $a) => $a['value'] === 'shipping_method'))[0]['choices'];
        $economy = $this->methodUid('tx_wscommerce_domain_model_shippingmethod', 'Paket Economy');
        $express = $this->methodUid('tx_wscommerce_domain_model_shippingmethod', 'Paket Express');
        $international = $this->methodUid('tx_wscommerce_domain_model_shippingmethod', 'Paket international');
        $pickup = $this->methodUid('tx_wscommerce_domain_model_shippingmethod', 'Abholung im Laden');
        self::assertSame(
            [
                "Paket Economy [$economy]",
                "Paket Express [$express]",
                "Paket international [$international]",
                "Abholung im Laden [$pickup]",
            ],
            array_column($shippingChoices, 'label'),
            'shipping methods of the folder'
        );
    }

    #[Test]
    public function productAttributesAndOperatorsAreCorrect(): void
    {
        $rendered = $this->renderRuleEditor($this->conditionsTree());
        $byMode = array_column($rendered['matches'], null, 1);
        $opt = json_decode(html_entity_decode($byMode['cart'][2]), true);
        $attr = array_column($opt['productAttributes'], null, 'value');

        $farbeUid = $this->attributeUid('farbe');
        $spuelmaschinenfestUid = $this->attributeUid('spuelmaschinenfest');
        $gewichtUid = $this->attributeUid('gewicht_g');
        $materialUid = $this->attributeUid('material');

        self::assertSame(
            [
                $attr['attr:' . $farbeUid]['kind'],
                count($attr['attr:' . $farbeUid]['choices']) >= 5,
                $attr['attr:' . $spuelmaschinenfestUid]['kind'],
                $attr['attr:' . $gewichtUid]['kind'],
                $attr['attr:' . $materialUid]['kind'],
            ],
            ['list', true, 'boolean', 'number', 'text'],
            'attribute kinds (farbe list with options, spuelmaschinenfest boolean, gewicht number, material text)'
        );

        self::assertTrue(
            count(array_filter($attr['category']['choices'], static fn(array $choice) => $choice['label'] === 'Kaffee' || str_ends_with($choice['label'], '› Kaffee'))) >= 1,
            'category paths'
        );

        self::assertSame(
            [
                ['value' => '>=', 'label' => 'mindestens'],
                ['value' => '!in', 'label' => 'ist keine von'],
            ],
            [$opt['operators']['number'][2], $opt['operators']['list'][1]],
            'operators labelled'
        );
    }

    #[Test]
    public function germanLabelsAndActionEditorOptions(): void
    {
        $rendered = $this->renderRuleEditor($this->conditionsTree());
        $byMode = array_column($rendered['matches'], null, 1);

        $labels = json_decode(html_entity_decode($byMode['cart'][3]), true);
        self::assertSame(
            ['Wenn', 'Artikel (nicht) im Warenkorb', 'Keine Bedingungen – die Regel gilt immer.'],
            [$labels['if'], $labels['addFound'], $labels['empty']],
            'labels German'
        );

        $actionOptions = json_decode(html_entity_decode($byMode['actions'][2]), true);
        self::assertFalse(
            array_key_exists('cartAttributes', $actionOptions),
            'actions editor: no cart attributes'
        );
    }

    #[Test]
    public function assetsAndActionExcerptsAreRendered(): void
    {
        $rendered = $this->renderRuleEditor($this->conditionsTree());
        $html = $rendered['html'];
        $result = $rendered['result'];

        $modules = array_map(static fn($item) => $item->getName(), $result['javaScriptModules'] ?? []);
        self::assertTrue(
            in_array('@wapplersystems/commerce/rule-conditions.js', $modules, true),
            'JS module requested'
        );
        self::assertTrue(
            in_array('EXT:ws_commerce/Resources/Public/Css/rule-conditions.css', $result['stylesheetFiles'] ?? [], true),
            'stylesheet requested'
        );

        preg_match('/<select[^>]*free_shipping\]"[^>]*>(.*?)<\/select>/s', $html, $fs);
        self::assertSame(
            3,
            substr_count($fs[1] ?? '', '<option'),
            'free shipping select with 3 options'
        );

        self::assertTrue(
            str_contains($html, 'value="buy_x_get_y"') && str_contains($html, 'value="fixed_item"'),
            'new action types offered'
        );
    }
}