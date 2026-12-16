<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Enums\Access\AccessCredentialType;
use App\Support\PublicId;
use PHPUnit\Framework\TestCase;
use Tests\Support\Access\FakeCredentialResolver;

/**
 * The tests' resolver answers as its contract says (docs/design.md ACC-4): the person a test said holds
 * a text, of the type it was made for, nobody for any other text, and a refusal for no text.
 */
final class FakeCredentialResolverTest extends TestCase
{
    public function test_it_answers_the_person_who_holds_a_text_and_nobody_for_any_other(): void
    {
        $at = new \DateTimeImmutable('@1000000000');
        $one = PublicId::fromBytes(str_repeat("\x03", 16));
        $two = PublicId::fromBytes(str_repeat("\x04", 16));
        $fake = new FakeCredentialResolver;
        $fake->holds('code_one', $one);
        $fake->holds('code_two', $two);

        $first = $fake->resolve('code_one', $at);
        $second = $fake->resolve('code_two', $at);
        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame($one->value, $first->personId->value);
        $this->assertSame($two->value, $second->personId->value);
        $this->assertSame(AccessCredentialType::Badge, $first->type);
        $this->assertNull($fake->resolve('code_on', $at));
        $this->assertNull($fake->resolve('code_one ', $at));
        $this->assertNull($fake->resolve(str_repeat('x', 512), $at));
        $this->assertSame(5, $fake->timesAsked());
    }

    public function test_no_text_is_refused_and_not_counted(): void
    {
        $fake = new FakeCredentialResolver;

        try {
            $fake->resolve('', new \DateTimeImmutable('@1000000000'));
            $this->fail('An empty text is no credential.');
        } catch (\InvalidArgumentException) {
            $this->assertSame(0, $fake->timesAsked());
        }
    }
}
