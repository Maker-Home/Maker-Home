<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Support\ActedBy;
use PHPUnit\Framework\TestCase;

/**
 * Who did an act (docs/design.md API-22): a person, a key that is never a person whatever its row key, or
 * the system, which is neither. The columns they write are the tests of KeyColumns' callers.
 */
final class ActedByTest extends TestCase
{
    public function test_a_person_is_that_person_alone(): void
    {
        $person = new Person;
        $person->id = 41;
        $other = new Person;
        $other->id = 42;
        $by = ActedBy::person($person);

        $this->assertSame([false, false, true, false], [$by->isKey(), $by->isSystem(), $by->isPerson($person), $by->isPerson($other)]);
    }

    public function test_a_key_is_never_a_person(): void
    {
        $key = new IntegrationKey;
        $key->id = 7;
        $person = new Person;
        $person->id = 7;
        $by = ActedBy::key($key);

        $this->assertSame([true, false, false], [$by->isKey(), $by->isSystem(), $by->isPerson($person)], 'A key is never a person, whatever its row key.');
    }

    public function test_the_system_is_neither(): void
    {
        $this->assertTrue(ActedBy::personOrSystem(null)->isSystem());
        $this->assertTrue(ActedBy::system()->isSystem());
        $this->assertFalse(ActedBy::system()->isKey());
    }
}
