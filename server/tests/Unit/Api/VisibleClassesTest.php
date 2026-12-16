<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\Api\VisibleClasses;
use App\Support\PublicId;
use PHPUnit\Framework\TestCase;

/**
 * What a caller sees of each person, kept for that caller (docs/design.md SEC-10, R129): asked once for
 * each person, kept apart by person and by caller, so one caller's sight of a person never serves another,
 * and asked again once it is forgotten.
 */
final class VisibleClassesTest extends TestCase
{
    public function test_each_person_is_asked_once_for_a_caller_and_asked_again_for_another_and_after_it_is_forgotten(): void
    {
        $one = PublicId::fromBytes(str_repeat("\1", 16));
        $two = PublicId::fromBytes(str_repeat("\2", 16));
        $caller = Caller::nobody();
        $other = Caller::nobody();
        $seen = new VisibleClasses;
        $asked = 0;
        $name = static function () use (&$asked): array {
            $asked++;

            return [VisibilityClass::Profile];
        };

        $this->assertSame([VisibilityClass::Profile], $seen->of($caller, $one, $name));
        $this->assertSame([VisibilityClass::Profile], $seen->of($caller, $one, static fn (): array => []));
        $this->assertSame([], $seen->of($caller, $two, static fn (): array => []), 'Another person is asked of their own.');
        $this->assertSame([], $seen->of($other, $one, static fn (): array => []), 'Another caller is asked of their own.');
        $this->assertSame(1, $asked);

        $seen->forget();

        $this->assertSame([], $seen->of($caller, $one, static fn (): array => []), 'Once forgotten, it is asked again.');
    }
}
