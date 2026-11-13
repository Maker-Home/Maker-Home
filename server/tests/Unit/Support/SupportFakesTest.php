<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;

/**
 * The fakes every later test stands on behave as their headers say.
 */
final class SupportFakesTest extends TestCase
{
    public function test_the_fixed_random_source_repeats_for_one_seed_and_moves_on(): void
    {
        $first = new FixedRandomSource('one');
        $again = new FixedRandomSource('one');

        $this->assertSame($first->bytes(40), $again->bytes(40));
        $this->assertNotSame($first->bytes(8), (new FixedRandomSource('two'))->bytes(8));
        $this->assertNotSame($first->bytes(8), $first->bytes(8));
        $value = $first->integer(10, 12);
        $this->assertGreaterThanOrEqual(10, $value);
        $this->assertLessThanOrEqual(12, $value);
    }

    public function test_queued_bytes_come_out_first(): void
    {
        $random = new FixedRandomSource;
        $random->queue('abc');

        $this->assertStringStartsWith('ab', $random->bytes(2));
        $this->assertStringStartsWith('c', $random->bytes(4));
        $this->assertSame(4, strlen($random->bytes(4)));
    }

    public function test_the_memory_logger_keeps_every_entry(): void
    {
        $logger = new MemoryLogger;
        $logger->warning('Retried', ['jobId' => 'j1']);
        $logger->info('Charged');

        $this->assertTrue($logger->has('warning', 'Retried'));
        $this->assertFalse($logger->has('error', 'Retried'));
        $this->assertSame(['Charged'], $logger->messages('info'));
        $this->assertSame(['jobId' => 'j1'], $logger->entries()[0]['context']);
    }

    public function test_static_settings_answer_each_type_and_refuse_the_rest(): void
    {
        $settings = new StaticSettings(['name' => 'Placeholder', 'seats' => 3, 'open' => true, 'bands' => ['adult' => 18]]);
        $settings->set('seats', 4);

        $this->assertSame('Placeholder', $settings->text('name'));
        $this->assertSame(4, $settings->integer('seats'));
        $this->assertTrue($settings->boolean('open'));
        $this->assertSame(['adult' => 18], $settings->structured('bands'));
        $this->assertFalse($settings->has('missing'));
        foreach ([static fn (): string => $settings->text('seats'), static fn (): int => $settings->integer('missing')] as $wrongRead) {
            try {
                $wrongRead();
                $this->fail('A wrong read was answered.');
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
