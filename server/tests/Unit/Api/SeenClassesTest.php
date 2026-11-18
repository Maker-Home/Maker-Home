<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\SeenClasses;
use App\Support\PublicId;
use PHPUnit\Framework\TestCase;

/**
 * What one answer's caller sees of each person, kept while that answer is written (docs/design.md SEC-10,
 * R129): asked once for each person in one answer, kept apart by person, and asked again once the next
 * answer starts, so one caller's sight of a person never serves another.
 */
final class SeenClassesTest extends TestCase
{
    public function test_each_person_is_asked_once_in_an_answer_and_asked_again_after_it(): void
    {
        $one = PublicId::fromBits(str_repeat("\1", 16));
        $two = PublicId::fromBits(str_repeat("\2", 16));
        $seen = new SeenClasses;
        $asked = 0;
        $name = static function () use (&$asked): array {
            $asked++;

            return [VisibilityClass::Name];
        };

        $this->assertSame([VisibilityClass::Name], $seen->of($one, $name));
        $this->assertSame([VisibilityClass::Name], $seen->of($one, static fn (): array => []));
        $this->assertSame([], $seen->of($two, static fn (): array => []), 'Another person is asked of their own.');
        $this->assertSame(1, $asked);

        $seen->forget();

        $this->assertSame([], $seen->of($one, static fn (): array => []), 'The next answer, perhaps another caller\'s, asks again.');
    }
}
