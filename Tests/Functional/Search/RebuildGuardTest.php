<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Search;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Search\RebuildGuard;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * One full search rebuild per site at a time: a second one only marks the site and returns, the running one builds
 * once more; single-product updates during a rebuild mark it too. Rounds are capped.
 */
final class RebuildGuardTest extends CommerceTestCase
{
    #[Test]
    public function aSecondRebuildMarksTheSiteAndTheRunningOneBuildsAgain(): void
    {
        $guard = $this->get(RebuildGuard::class);
        $rounds = 0;
        $nested = 'not called';
        $written = $guard->run('main', function () use ($guard, &$rounds, &$nested): int {
            $rounds++;
            if ($rounds === 1) {
                $nested = $guard->run('main', static fn(): int => 99);
                self::assertTrue($guard->run('other', static fn(): int => 1) === 1, 'other sites are not blocked');
            }
            return 7;
        });

        self::assertNull($nested, 'the second rebuild does not run');
        self::assertSame(2, $rounds, 'the running rebuild builds once more');
        self::assertSame(7, $written);
        self::assertFalse($guard->isMarked('main'));
        self::assertSame(3, $guard->run('main', static fn(): int => 3), 'lock released afterwards');
    }

    #[Test]
    public function updatesDuringARebuildMarkTheSiteOnlyWhileItRuns(): void
    {
        $guard = $this->get(RebuildGuard::class);
        $guard->noteChange('main');
        self::assertFalse($guard->isMarked('main'), 'no rebuild running');

        $rounds = 0;
        $guard->run('main', function () use ($guard, &$rounds): int {
            if (++$rounds === 1) {
                $guard->noteChange('main');
            }
            return 0;
        });
        self::assertSame(2, $rounds);

        $rounds = 0;
        $guard->run('main', function () use ($guard, &$rounds): int {
            $rounds++;
            $guard->noteChange('main');
            return 0;
        });
        self::assertSame(3, $rounds, 'capped: changes faster than a rebuild wait for the next trigger');
    }
}
