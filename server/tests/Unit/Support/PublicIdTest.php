<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\RefusalType;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/**
 * A public id: made from the random source over the alphabet, drawn again where it would begin with the
 * reserved prefix, derived under a key, and read back from outside (SEC-10).
 */
final class PublicIdTest extends TestCase
{
    public function test_the_generator_makes_ids_of_the_length_from_the_alphabet(): void
    {
        $generator = new PublicIdGenerator(new FixedRandomSource);
        $seen = [];
        for ($draw = 0; $draw < 200; $draw++) {
            $id = $generator->next()->value;
            $this->assertMatchesRegularExpression('/\A[0-9A-Za-z]{'.PublicId::LENGTH.'}\z/', $id);
            $seen[$id] = true;
        }

        $this->assertCount(200, $seen);
    }

    public function test_each_usable_byte_gives_its_character_and_a_byte_from_248_is_dropped(): void
    {
        $random = new FixedRandomSource;
        // 0 → 0, 61 → z, 62 → 0 again, 247 → z, and 248 and 255 give nothing, so 9 and 10 finish the id.
        $random->queue("\x00\x3d\x3e\xf7\xf8\xff\x01\x02\x09\x0a");

        $this->assertSame('0z0z129A', (new PublicIdGenerator($random))->next()->value);
    }

    public function test_an_id_that_would_begin_with_the_reserved_prefix_is_drawn_again(): void
    {
        $random = new FixedRandomSource;
        // p is 51 and 0 is 0: the first eight characters would be p0AAAAAA, so they are dropped.
        $random->queue("\x33\x00".str_repeat("\x0a", 6).str_repeat("\x01", PublicId::LENGTH));

        $this->assertSame(str_repeat('1', PublicId::LENGTH), (new PublicIdGenerator($random))->next()->value);
    }

    public function test_the_same_random_sequence_gives_the_same_ids(): void
    {
        $this->assertSame(
            (new PublicIdGenerator(new FixedRandomSource('seed')))->next()->value,
            (new PublicIdGenerator(new FixedRandomSource('seed')))->next()->value,
        );
    }

    public function test_an_id_derived_under_a_key_is_the_same_every_time_and_differs_by_key(): void
    {
        $once = PublicId::derived('Square', 'one key');

        $this->assertSame($once->value, PublicId::derived('Square', 'one key')->value);
        $this->assertNotSame($once->value, PublicId::derived('Square', 'another key')->value);
        $this->assertMatchesRegularExpression('/\A[0-9A-Za-z]{'.PublicId::LENGTH.'}\z/', $once->value);
    }

    public function test_an_id_from_outside_is_read_back(): void
    {
        $original = PublicId::fromStream(random_bytes(...));
        $read = PublicId::fromText($original->value);

        $this->assertInstanceOf(PublicId::class, $read);
        $this->assertTrue($original->equals($read));
    }

    public function test_a_malformed_id_is_refused_as_malformed(): void
    {
        $one = str_repeat('a', PublicId::LENGTH);
        foreach (['', str_repeat('a', PublicId::LENGTH - 1), str_repeat('a', PublicId::LENGTH + 1), str_repeat('-', PublicId::LENGTH), $one."\n"] as $text) {
            $result = PublicId::fromText($text);
            $this->assertInstanceOf(Refusal::class, $result);
            $this->assertSame(RefusalCode::InvalidArgument, $result->code);
            $this->assertSame(RefusalType::InvalidArgument, $result->type());
        }
    }
}
