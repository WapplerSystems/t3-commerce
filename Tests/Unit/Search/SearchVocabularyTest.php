<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Unit\Search;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use WapplerSystems\Commerce\Search\SearchVocabulary as V;

/** Synonyms and stop words as editors write them in the site settings. */
final class SearchVocabularyTest extends UnitTestCase
{
    private const TEXT = "Mühle, Grinder, HANDMÜHLE\n# comment, ignored\nBarista => Kaffeeprofi, Gastro\nbarista => Profi\nen: mug, cup\nfr: tasse, bol\n  \nsolo\n";

    #[Test]
    public function synonymGroupsOneWayRulesAndLanguageLines(): void
    {
        self::assertSame([
            'barista' => ['kaffeeprofi', 'gastro', 'profi'],
            'grinder' => ['mühle', 'handmühle'],
            'handmühle' => ['mühle', 'grinder'],
            'mühle' => ['grinder', 'handmühle'],
        ], V::synonyms(self::TEXT, 'de'), 'mutual group, lower case, one-way merged, own language only');
        self::assertSame(['barista', 'cup', 'grinder', 'handmühle', 'mug', 'mühle'], array_keys(V::synonyms(self::TEXT, 'en')), 'English index gets the en line as well');
        self::assertSame(['a', 'b'], array_keys(V::synonyms('de: a, b', 'de_CH')), 'language code from a locale like de_CH');
    }

    #[Test]
    public function stopWords(): void
    {
        self::assertSame(['das', 'der', 'die'], V::stopWords("der, die,das\ndie\nen: the, a\n# x", 'de'), 'comma and lines, unique, sorted, language lines');
        self::assertSame(['a', 'der', 'the'], V::stopWords("der\nen: the, a", 'en'));
    }

    #[Test]
    public function emptyJunkAndOverlongInput(): void
    {
        self::assertSame([[], [], []], [V::synonyms('', 'de'), V::stopWords(" , ;\n", 'de'), V::synonyms('=> x', 'de')]);
        self::assertSame([100, 1], array_map('mb_strlen', array_keys(V::synonyms(str_repeat('x', 150) . ', y', 'de'))), 'long words cut to 100 characters');
    }
}
