<?php

/**
 * Demo catalog for `wscommerce:demo`: every product type with attributes and attribute sets – a fictional coffee shop.
 * Fictional products and brands only. Keys of "products" are internal references (links, bundles, variants).
 * Option values are referenced by their label. Existing attributes with the same code are reused.
 */
return [
    'folder' => 'Commerce Demo',

    'categories' => [
        'coffee' => 'Kaffee',
        'equipment' => 'Zubehör',
        'clothing' => 'Bekleidung',
        'courses' => 'Kurse',
        'media' => 'Digitale Medien',
        'kits' => 'Sets und Pakete',
    ],

    'customer_groups' => [
        'dealer' => 'Händler (Demo)',
    ],

    'attributes' => [
        'farbe' => ['label' => 'Farbe', 'input' => 'select', 'variant_axis' => true, 'filterable' => true,
            'options' => ['Rot' => '#c0392b', 'Blau' => '#2471a3', 'Schwarz' => '#1c1c1c', 'Orange' => '#e67e22', 'Grün' => '#1e8449']],
        'groesse' => ['label' => 'Größe', 'input' => 'select', 'variant_axis' => true, 'filterable' => true,
            'options' => ['XS' => null, 'S' => null, 'M' => null, 'L' => null, 'XL' => null]],
        'packung' => ['label' => 'Packung', 'input' => 'select', 'variant_axis' => true, 'filterable' => true,
            'options' => ['250 g' => null, '500 g' => null, '1 kg' => null]],
        'material' => ['label' => 'Material', 'input' => 'text', 'comparable' => true, 'required' => true, 'translatable' => true, 'searchable' => true],
        'pflegehinweis' => ['label' => 'Pflegehinweis', 'input' => 'textarea', 'translatable' => true],
        'spuelmaschinenfest' => ['label' => 'Spülmaschinenfest', 'input' => 'boolean', 'comparable' => true, 'filterable' => true],
        'gewicht_g' => ['label' => 'Gewicht', 'input' => 'number', 'unit' => 'g', 'sortable' => true, 'comparable' => true],
        'inhalt_ml' => ['label' => 'Inhalt', 'input' => 'decimal', 'unit' => 'ml', 'comparable' => true, 'sortable' => true],
        'herkunft' => ['label' => 'Herkunft', 'input' => 'multiselect', 'filterable' => true, 'comparable' => true,
            'options' => ['Brasilien' => null, 'Kolumbien' => null, 'Äthiopien' => null, 'Guatemala' => null, 'Indien' => null]],
        'roestgrad' => ['label' => 'Röstgrad', 'input' => 'select', 'comparable' => true, 'filterable' => true,
            'options' => ['Hell' => null, 'Mittel' => null, 'Dunkel' => null]],
        'markteinfuehrung' => ['label' => 'Markteinführung', 'input' => 'date', 'sortable' => true],
        'kursdatum' => ['label' => 'Kursbeginn', 'input' => 'date', 'comparable' => true, 'sortable' => true, 'filterable' => true],
        'kursdauer_h' => ['label' => 'Kursdauer', 'input' => 'decimal', 'comparable' => true, 'unit' => 'h'],
        'kursort' => ['label' => 'Kursort', 'input' => 'select', 'comparable' => true, 'filterable' => true,
            'options' => ['Berlin' => null, 'Wien' => null, 'Zürich' => null, 'Online' => null]],
        'sprache' => ['label' => 'Sprache', 'input' => 'multiselect', 'comparable' => true, 'filterable' => true,
            'options' => ['Deutsch' => null, 'Französisch' => null, 'Englisch' => null]],
        'max_teilnehmer' => ['label' => 'Max. Teilnehmende', 'input' => 'number', 'comparable' => true],
        'dateiformat' => ['label' => 'Dateiformat', 'input' => 'select', 'comparable' => true, 'filterable' => true,
            'options' => ['PDF' => null, 'EPUB' => null, 'MP4' => null]],
        'seitenzahl' => ['label' => 'Seitenzahl', 'input' => 'number', 'comparable' => true],
        'laufzeit_min' => ['label' => 'Laufzeit', 'input' => 'number', 'comparable' => true, 'unit' => 'min'],
    ],

    'sets' => [
        'clothing' => ['title' => 'Bekleidung', 'groups' => [
            'Allgemein' => ['material', 'pflegehinweis', 'gewicht_g'],
            'Variante' => ['farbe', 'groesse'],
        ]],
        'equipment' => ['title' => 'Zubehör', 'groups' => [
            'Allgemein' => ['material', 'gewicht_g', 'markteinfuehrung'],
            'Eigenschaften' => ['inhalt_ml', 'spuelmaschinenfest'],
            'Variante' => ['farbe'],
        ]],
        'coffee' => ['title' => 'Kaffee', 'groups' => [
            'Kaffee' => ['herkunft', 'roestgrad'],
            'Variante' => ['packung'],
        ]],
        'courses' => ['title' => 'Kurs', 'groups' => [
            'Kurs' => ['kursdatum', 'kursdauer_h', 'kursort', 'sprache', 'max_teilnehmer'],
        ]],
        'media' => ['title' => 'Digitale Medien', 'groups' => [
            'Medium' => ['dateiformat', 'seitenzahl', 'laufzeit_min', 'sprache'],
        ]],
        'kits' => ['title' => 'Sets und Pakete', 'groups' => [
            'Allgemein' => ['gewicht_g'],
        ]],
    ],

    'products' => [
        // ---- simple
        'grinder' => ['type' => 'simple', 'title' => 'Handmühle Classic', 'sku' => 'DEMO-MUEHLE-01', 'set' => 'equipment',
            'price' => '79.00', 'special_price' => '69.00', 'stock' => 25, 'weight' => '0.34', 'categories' => ['equipment'],
            'values' => ['material' => 'Edelstahl, Keramik-Mahlwerk', 'gewicht_g' => 340, 'markteinfuehrung' => '2025-03-01',
                'spuelmaschinenfest' => false, 'farbe' => 'Schwarz']],
        'cup' => ['type' => 'simple', 'title' => 'Espressotasse Porzellan', 'sku' => 'DEMO-TASSE-01', 'set' => 'equipment',
            'price' => '14.50', 'stock' => 300, 'weight' => '0.18', 'categories' => ['equipment'],
            'values' => ['material' => 'Porzellan', 'gewicht_g' => 180, 'inhalt_ml' => '80', 'spuelmaschinenfest' => true, 'farbe' => 'Blau'],
            'tier_prices' => [
                ['min_qty' => 10, 'value' => '12.90'],
                ['min_qty' => 50, 'value' => '11.50'],
                ['group' => 'dealer', 'min_qty' => 1, 'value' => '20', 'value_type' => 'discount'],
            ]],
        'filter' => ['type' => 'simple', 'title' => 'Papierfilter Größe 4 (100 Stück)', 'sku' => 'DEMO-FILTER-04', 'set' => 'equipment',
            'price' => '3.20', 'stock' => 2000, 'weight' => '0.07', 'categories' => ['equipment'],
            'values' => ['material' => 'Filterpapier, ungebleicht', 'gewicht_g' => 68, 'spuelmaschinenfest' => false],
            'custom_options' => [
                ['title' => 'Vorratsdose', 'input_type' => 'checkbox', 'values' => [['title' => 'Dose klein', 'price' => '18.00'], ['title' => 'Dose groß', 'price' => '32.00']]],
            ]],
        'shirt' => ['type' => 'simple', 'title' => 'Barista-Shirt Bio-Baumwolle', 'sku' => 'DEMO-SHIRT-01', 'set' => 'clothing',
            'price' => '49.00', 'stock' => 60, 'weight' => '0.15', 'categories' => ['clothing'],
            'values' => ['material' => '100 % Bio-Baumwolle', 'pflegehinweis' => "Waschen bei 40 °C\nNicht im Trockner trocknen",
                'gewicht_g' => 150, 'farbe' => 'Blau', 'groesse' => 'M'],
            'custom_options' => [
                ['title' => 'Logo-Druck', 'input_type' => 'dropdown', 'values' => [['title' => 'Brust links', 'price' => '8.00'], ['title' => 'Rücken', 'price' => '15.00']]],
                ['title' => 'Namensdruck', 'input_type' => 'field', 'price' => '10.00', 'max_characters' => 20],
            ]],

        // ---- configurable (variants are simple products with parent)
        'jacket' => ['type' => 'configurable', 'title' => 'Barista-Jacke Canvas', 'sku' => 'DEMO-JACKE', 'set' => 'clothing', 'categories' => ['clothing'],
            'values' => ['material' => 'Canvas, Baumwolle', 'pflegehinweis' => 'Waschen bei 40 °C', 'gewicht_g' => 520],
            'variants' => [
                ['sku' => 'DEMO-JACKE-ROT-S', 'price' => '189.00', 'stock' => 4, 'values' => ['farbe' => 'Rot', 'groesse' => 'S']],
                ['sku' => 'DEMO-JACKE-ROT-M', 'price' => '189.00', 'stock' => 7, 'values' => ['farbe' => 'Rot', 'groesse' => 'M']],
                ['sku' => 'DEMO-JACKE-ROT-L', 'price' => '189.00', 'stock' => 0, 'values' => ['farbe' => 'Rot', 'groesse' => 'L']],
                ['sku' => 'DEMO-JACKE-SCHWARZ-S', 'price' => '189.00', 'stock' => 3, 'values' => ['farbe' => 'Schwarz', 'groesse' => 'S']],
                ['sku' => 'DEMO-JACKE-SCHWARZ-M', 'price' => '189.00', 'stock' => 9, 'values' => ['farbe' => 'Schwarz', 'groesse' => 'M']],
                ['sku' => 'DEMO-JACKE-SCHWARZ-L', 'price' => '189.00', 'special_price' => '159.00', 'stock' => 2, 'values' => ['farbe' => 'Schwarz', 'groesse' => 'L']],
            ]],
        'beans' => ['type' => 'configurable', 'title' => 'Espresso Hausmischung', 'sku' => 'DEMO-BOHNEN', 'set' => 'coffee', 'categories' => ['coffee'],
            'values' => ['herkunft' => ['Brasilien', 'Äthiopien'], 'roestgrad' => 'Dunkel'],
            'variants' => [
                ['sku' => 'DEMO-BOHNEN-250', 'price' => '14.90', 'stock' => 6, 'weight' => '0.25', 'values' => ['packung' => '250 g']],
                ['sku' => 'DEMO-BOHNEN-500', 'price' => '27.90', 'stock' => 8, 'weight' => '0.50', 'values' => ['packung' => '500 g']],
                ['sku' => 'DEMO-BOHNEN-1000', 'price' => '49.90', 'stock' => 3, 'weight' => '1.00', 'values' => ['packung' => '1 kg']],
            ]],

        // ---- virtual
        'course_basic' => ['type' => 'virtual', 'title' => 'Barista-Grundkurs (2 Tage)', 'sku' => 'DEMO-KURS-GRUND', 'set' => 'courses',
            'price' => '890.00', 'stock' => 12, 'categories' => ['courses'],
            'values' => ['kursdatum' => '2027-03-15', 'kursdauer_h' => '16', 'kursort' => 'Berlin', 'sprache' => ['Deutsch'], 'max_teilnehmer' => 12],
            'tier_prices' => [['group' => 'dealer', 'min_qty' => 1, 'value' => '790.00']]],
        'course_expert' => ['type' => 'virtual', 'title' => 'Latte-Art-Workshop (1 Tag)', 'sku' => 'DEMO-KURS-LATTE', 'set' => 'courses',
            'price' => '450.00', 'stock' => 10, 'categories' => ['courses'],
            'values' => ['kursdatum' => '2027-04-22', 'kursdauer_h' => '8', 'kursort' => 'Wien', 'sprache' => ['Deutsch', 'Englisch'], 'max_teilnehmer' => 10]],
        'service' => ['type' => 'virtual', 'title' => 'Maschinenservice vor Ort (pro Gerät)', 'sku' => 'DEMO-SERVICE',
            'price' => '35.00', 'stock' => 999, 'categories' => ['courses']],

        // ---- downloadable (link records without files: upload them in the backend)
        'manual' => ['type' => 'downloadable', 'title' => 'Rezeptbuch Espresso (PDF)', 'sku' => 'DEMO-REZEPTBUCH', 'set' => 'media',
            'price' => '39.00', 'categories' => ['media'],
            'values' => ['dateiformat' => 'PDF', 'seitenzahl' => 180, 'sprache' => ['Deutsch']],
            'downloadable_links' => [['title' => 'Rezeptbuch (PDF)', 'max_downloads' => 5, 'expiry_days' => 30], ['title' => 'Latte-Art-Vorlagen', 'price' => '9.00']]],
        'video' => ['type' => 'downloadable', 'title' => 'Videokurs Milchschaum', 'sku' => 'DEMO-VIDEO-MILCH', 'set' => 'media',
            'price' => '59.00', 'categories' => ['media'],
            'values' => ['dateiformat' => 'MP4', 'laufzeit_min' => 95, 'sprache' => ['Deutsch', 'Englisch']],
            'downloadable_links' => [['title' => 'Videokurs (MP4, 1080p)', 'max_downloads' => 3, 'expiry_days' => 90]]],

        // ---- grouped (parts are bought individually, default_qty is a suggestion)
        'starter_kit' => ['type' => 'grouped', 'title' => 'Starterset Filterkaffee', 'sku' => 'DEMO-SET-START', 'set' => 'kits', 'categories' => ['kits', 'equipment'],
            'grouped' => [['grinder', 1], ['cup', 3], ['filter', 2]]],
        'training_pack' => ['type' => 'grouped', 'title' => 'Kurspaket Barista', 'sku' => 'DEMO-SET-KURSE', 'categories' => ['kits', 'courses'],
            'grouped' => [['course_basic', 1], ['course_expert', 1]]],

        // ---- bundle
        'espresso_kit' => ['type' => 'bundle', 'title' => 'Espresso-Paket', 'sku' => 'DEMO-BUNDLE-ESPRESSO', 'set' => 'kits', 'price_type' => 'dynamic',
            'categories' => ['kits', 'coffee'], 'values' => ['gewicht_g' => 2400],
            'bundle_options' => [
                ['title' => 'Bohnen', 'input_type' => 'radio', 'required' => true, 'selections' => [['beans:DEMO-BOHNEN-250', 1, 'default'], ['beans:DEMO-BOHNEN-500', 1], ['beans:DEMO-BOHNEN-1000', 1]]],
                ['title' => 'Tassen', 'input_type' => 'select', 'required' => true, 'selections' => [['cup', 3, 'default', 'can_change_qty']]],
                ['title' => 'Mühle', 'input_type' => 'checkbox', 'selections' => [['grinder', 1]]],
            ]],
        'course_bundle' => ['type' => 'bundle', 'title' => 'Kurs mit Rezeptbuch', 'sku' => 'DEMO-BUNDLE-KURS', 'price_type' => 'fixed', 'price' => '899.00',
            'categories' => ['kits', 'courses'],
            'bundle_options' => [
                ['title' => 'Kurs', 'input_type' => 'radio', 'required' => true, 'selections' => [['course_basic', 1, 'default'], ['course_expert', 1, null, null, '-400.00']]],
                ['title' => 'Rezeptbuch', 'input_type' => 'checkbox', 'selections' => [['manual', 1, 'default']]],
            ]],
    ],

    // product links: related / upsell / crosssell
    'links' => [
        'grinder' => ['related' => ['cup'], 'upsell' => ['beans'], 'crosssell' => ['course_basic']],
        'beans' => ['related' => ['grinder', 'cup'], 'crosssell' => ['course_expert', 'service']],
        'jacket' => ['related' => ['shirt']],
        'course_basic' => ['crosssell' => ['manual', 'video'], 'upsell' => ['course_bundle']],
    ],

    // frontend pages below the demo folder: a listing of everything, one listing per category, the detail page
    'pages' => [
        'shop' => ['title' => 'Shop', 'header' => 'Alle Produkte', 'items_per_page' => 9],
        'detail' => ['title' => 'Produkt'],
        'cart' => ['title' => 'Warenkorb'],
        'checkout' => ['title' => 'Kasse'],
        'account' => ['title' => 'Mein Konto'],
        // product search (Meilisearch; needs commerce.search.enabled, otherwise it shows the product list)
        'search' => ['title' => 'Suche', 'items_per_page' => 9],
    ],

    // checkout configuration: Swiss and German/Austrian VAT, a few shipping and payment methods
    'checkout' => [
        'tax_rates' => [
            ['title' => 'CH Normalsatz', 'tax_class' => 'standard', 'country' => 'CH', 'rate' => '8.1'],
            ['title' => 'CH reduziert', 'tax_class' => 'reduced', 'country' => 'CH', 'rate' => '2.6'],
            ['title' => 'CH Sondersatz', 'tax_class' => 'special', 'country' => 'CH', 'rate' => '3.8'],
            ['title' => 'LI Normalsatz', 'tax_class' => 'standard', 'country' => 'LI', 'rate' => '8.1'],
            ['title' => 'LI reduziert', 'tax_class' => 'reduced', 'country' => 'LI', 'rate' => '2.6'],
            ['title' => 'DE Normalsatz', 'tax_class' => 'standard', 'country' => 'DE', 'rate' => '19'],
            ['title' => 'DE ermässigt', 'tax_class' => 'reduced', 'country' => 'DE', 'rate' => '7'],
            ['title' => 'AT Normalsatz', 'tax_class' => 'standard', 'country' => 'AT', 'rate' => '20'],
            ['title' => 'AT ermässigt', 'tax_class' => 'reduced', 'country' => 'AT', 'rate' => '10'],
        ],
        'shipping_methods' => [
            ['title' => 'Paket Economy', 'description' => '3–5 Werktage', 'price' => '9.00', 'free_from' => '150', 'countries' => 'CH,LI'],
            ['title' => 'Paket Express', 'description' => 'Nächster Werktag', 'price' => '19.00', 'countries' => 'CH,LI'],
            // by weight: up to 2 kg 19.00, up to 10 kg 29.00, up to 30 kg 49.00; heavier parcels are not offered
            ['title' => 'Paket international', 'description' => '5–8 Werktage', 'price' => '29.00', 'countries' => 'DE,AT', 'weight_rates' => "2 = 19.00\n10 = 29.00\n30 = 49.00"],
            ['title' => 'Abholung im Laden', 'description' => 'Nach Bestätigung per E-Mail', 'price' => '0', 'pickup' => 1],
        ],
        'payment_methods' => [
            ['title' => 'Rechnung', 'provider' => 'invoice', 'description' => 'Zahlbar innert 30 Tagen.', 'max_order_total' => '2000', 'countries' => 'CH,LI'],
            ['title' => 'Vorkasse', 'provider' => 'prepayment', 'description' => 'Versand nach Zahlungseingang.'],
            // only offered when the test provider is enabled ($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['ws_commerce']['testPaymentProvider'])
            ['title' => 'Online-Zahlung (Test)', 'provider' => 'test', 'description' => 'Simulierte Zahlungsseite – kein echtes Geld.'],
            // only together with the pickup (titles of shipping methods above)
            ['title' => 'Barzahlung bei Abholung', 'provider' => 'cash', 'fee' => '0', 'shipping_methods' => ['Abholung im Laden']],
        ],
    ],

    // price rules (concept 6a): a dealer discount on clothing, a coupon with a limit, free shipping from 100
    'price_rules' => [
        ['title' => 'Händlerrabatt Bekleidung 15 %', 'rule_type' => 'catalog', 'action_type' => 'percent', 'discount' => '15', 'group' => 'dealer', 'categories' => ['clothing']],
        ['title' => 'Willkommensgutschein', 'rule_type' => 'cart', 'action_type' => 'percent', 'discount' => '10', 'max_discount' => '50', 'coupon_code' => 'DEMO10', 'uses_per_customer' => 1],
        ['title' => 'Gratisversand ab 100', 'rule_type' => 'cart', 'action_type' => 'fixed', 'discount' => '0', 'free_shipping' => 1, 'min_subtotal' => '100', 'coupon_code' => 'VERSANDFREI'],
    ],
];
