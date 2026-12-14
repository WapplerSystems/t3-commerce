<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Unit\Address;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use WapplerSystems\Commerce\Address\Regions;

final class RegionsTest extends UnitTestCase
{
    #[Test]
    public function normalizesCodeNameAndPrefixedCode(): void
    {
        foreach (['MI', 'mi', ' Michigan ', 'MICHIGAN', 'US-MI', 'us-mi'] as $input) {
            self::assertSame('MI', Regions::normalize('US', $input), $input);
        }
        self::assertSame('QC', Regions::normalize('ca', 'Quebec'));
        self::assertSame('Atlantis', Regions::normalize('US', 'Atlantis'), 'unknown names are kept');
        self::assertSame('Zürich', Regions::normalize('CH', ' Zürich '), 'countries without a list: trimmed text');
        self::assertSame('', Regions::normalize('US', '  '));
    }

    #[Test]
    public function countriesWithRegionsAndValidity(): void
    {
        self::assertSame(['US', 'CA'], Regions::countries());
        self::assertTrue(Regions::has('us'));
        self::assertFalse(Regions::has('DE'));
        self::assertCount(51, Regions::forCountry('US'), '50 states and DC');
        self::assertTrue(Regions::isValid('US', 'Texas'));
        self::assertFalse(Regions::isValid('US', 'Atlantis'));
        self::assertTrue(Regions::isValid('DE', 'Bayern'), 'no list: anything');
    }
}
