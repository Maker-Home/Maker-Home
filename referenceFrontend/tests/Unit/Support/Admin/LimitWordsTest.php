<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\CountedBy;
use App\ApiClient\RateLimitClass;
use App\Support\Admin\LimitWords;
use PHPUnit\Framework\TestCase;

/**
 * The rate limits' words: every kind of limit and what it counts by in plain words, a value this client
 * does not know included, and a wait said in units a person reads.
 */
final class LimitWordsTest extends TestCase
{
    public function test_every_kind_of_limit_and_what_it_counts_by_has_words_and_no_code_value_is_shown(): void
    {
        foreach (RateLimitClass::cases() as $class) {
            $this->assertNotSame($class->value, LimitWords::limit($class));
            $this->assertSame(LimitWords::limit($class), LimitWords::limit($class->value), 'The text the API sent reads as its case does.');
        }
        foreach (CountedBy::cases() as $countedBy) {
            $this->assertNotSame($countedBy->value, LimitWords::countedBy($countedBy));
        }
        $this->assertSame('Signing in', LimitWords::limit(RateLimitClass::SignIn));
        $this->assertSame('Door and tool readers', LimitWords::limit(RateLimitClass::AccessCheck));
        $this->assertSame('Door bell', LimitWords::limit('doorBell'));
        $this->assertSame('Device id', LimitWords::countedBy('deviceId'));
        $this->assertSame('IP address', LimitWords::countedBy(CountedBy::Address));
    }

    public function test_a_wait_is_said_in_seconds_minutes_or_hours(): void
    {
        $this->assertSame('A moment', LimitWords::wait(1));
        $this->assertSame('42 seconds', LimitWords::wait(42));
        $this->assertSame('5 minutes', LimitWords::wait(300));
        $this->assertSame('3 hours', LimitWords::wait(10800));
    }
}
