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

final class PublicIdTest extends TestCase
{
    public function test_zero_bits_are_twenty_two_zeros(): void
    {
        $this->assertSame(str_repeat('0', 22), PublicId::fromBits(str_repeat("\0", 16))->value);
    }

    public function test_the_largest_value_fits_in_twenty_two_characters(): void
    {
        // 2^128 - 1 in base 62.
        $this->assertSame('7n42DGM5Tflk9n8mt7Fhc7', PublicId::fromBits(str_repeat("\xff", 16))->value);
    }

    public function test_small_values_are_written_in_base62(): void
    {
        $this->assertSame(str_repeat('0', 20).'10', PublicId::fromBits(str_repeat("\0", 15)."\x3e")->value);
        $this->assertSame(str_repeat('0', 21).'z', PublicId::fromBits(str_repeat("\0", 15)."\x3d")->value);
    }

    public function test_anything_but_sixteen_bytes_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        PublicId::fromBits(str_repeat("\0", 15));
    }

    public function test_the_generator_makes_well_formed_distinct_ids(): void
    {
        $generator = new PublicIdGenerator(new FixedRandomSource);
        $first = $generator->next();
        $second = $generator->next();

        $this->assertMatchesRegularExpression('/^[0-9A-Za-z]{22}\z/', $first->value);
        $this->assertFalse($first->equals($second));
    }

    public function test_the_same_random_sequence_gives_the_same_ids(): void
    {
        $this->assertSame(
            (new PublicIdGenerator(new FixedRandomSource('seed')))->next()->value,
            (new PublicIdGenerator(new FixedRandomSource('seed')))->next()->value,
        );
    }

    public function test_an_id_from_outside_is_read_back(): void
    {
        $original = PublicId::fromBits(random_bytes(16));
        $read = PublicId::fromText($original->value);

        $this->assertInstanceOf(PublicId::class, $read);
        $this->assertTrue($original->equals($read));
    }

    public function test_a_malformed_id_is_refused_as_malformed(): void
    {
        foreach (['', 'short', str_repeat('a', 23), str_repeat('-', 22), str_repeat('a', 21)."\n", str_repeat('a', 22)."\n"] as $text) {
            $result = PublicId::fromText($text);
            $this->assertInstanceOf(Refusal::class, $result);
            $this->assertSame(RefusalCode::InvalidArgument, $result->code);
            $this->assertSame(RefusalType::InvalidArgument, $result->type());
        }
    }
}
