<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Contracts\RandomSource;
use App\Support\Audit\AuditPathViolation;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\Support\FixedRandomSource;
use Tests\TestCase;

/**
 * A record's public id is made from the system's random source at its first save, is its route key,
 * never changes, and the row key stays on the server (docs/design.md SEC-10).
 */
final class HasPublicIdTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $this->app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
    }

    public function test_the_public_id_is_made_at_the_first_save_from_the_random_source(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'identified']));

        $this->assertInstanceOf(PublicId::class, $thing->publicId());
        $this->assertSame(PublicId::LENGTH, strlen($thing->public_id));
        $this->assertSame('public_id', $thing->getRouteKeyName());
        $this->assertArrayNotHasKey('id', $thing->toArray());
        $this->assertSame($thing->public_id, $thing->toArray()['public_id']);
    }

    public function test_the_id_comes_from_the_bound_random_source(): void
    {
        $random = new FixedRandomSource;
        $random->queue(str_repeat("\x00", 15)."\x07");
        $this->app->instance(RandomSource::class, $random);
        $this->app->forgetInstance(PublicIdGenerator::class);

        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'fixed']));

        $this->assertSame(PublicId::fromBits(str_repeat("\x00", 15)."\x07")->value, $thing->public_id);
    }

    public function test_a_record_keeps_the_public_id_it_was_made_with(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'steady']));

        $this->expectException(AuditPathViolation::class);
        DB::transaction(function () use ($thing): void {
            $thing->public_id = 'An0therId0000000000000';
            $thing->save();
        });
    }
}
