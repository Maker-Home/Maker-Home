<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Services\Audit\CurrentActorContext;
use App\Support\Audit\Actor;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeActorContext;

/**
 * The actor is set where the work begins and put back when scoped work ends, however it ends.
 */
final class CurrentActorContextTest extends TestCase
{
    public function test_nobody_is_acting_until_someone_is_set(): void
    {
        $context = new CurrentActorContext;
        $this->assertNull($context->current());

        $person = FakeActorContext::person();
        $context->actAs($person);
        $this->assertSame($person, $context->current());

        $context->forget();
        $this->assertNull($context->current());
    }

    public function test_scoped_work_puts_back_the_actor_before_even_when_it_throws(): void
    {
        $context = new CurrentActorContext;
        $person = FakeActorContext::person();
        $job = FakeActorContext::job();
        $context->actAs($person);

        $seen = $context->actingAs($job, fn (): ?Actor => $context->current());
        try {
            $context->actingAs($job, static function (): never {
                throw new \RuntimeException('The work failed.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame($job, $seen);
        $this->assertSame($person, $context->current());
    }
}
