<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use Database\Fixtures\AccessBenchFixture;
use Tests\Support\Database\ClassDatabaseOfItsOwn;

/**
 * A later load of the samples where an admin revoked the bench reader's key (docs/design.md ACC-4, D209),
 * in a database of the class's own, since the bench reader of the run's own database is the one other
 * tests read. A revoke is an admin's own act, so each later load leaves the reader exactly as it is, makes
 * no key, says so, and ends well.
 */
final class BenchReaderRevokedTest extends HardwareTestCase
{
    use ClassDatabaseOfItsOwn;

    public function test_loads_after_the_bench_readers_key_was_revoked_leave_the_reader_as_it_is_and_end_well(): void
    {
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString(AccessBenchFixture::KEY, $output);
        $keys = $this->app->make(IntegrationKeyService::class);
        $known = $keys->liveKeyOf(AccessBenchFixture::KEY);
        $this->assertInstanceOf(IntegrationKey::class, $known);
        $reader = $this->app->make(HardwareService::class)->ofKey($known);
        $this->assertInstanceOf(Hardware::class, $reader);

        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$known->public_id, headers: $this->admin()['headers'])->assertStatus(200)->assertJsonPath('state', 'revoked');
        $this->assertNull($keys->liveKeyOf(AccessBenchFixture::KEY));

        foreach ([1, 2] as $load) {
            [$exit, $output] = $this->runCommand('mh:db:load-samples');
            $this->assertSame(0, $exit, $output);
            $this->assertStringContainsString('The bench reader\'s key was revoked, so it is left as it is.', $output, "Load {$load} says so.");
            $this->assertStringNotContainsString(AccessBenchFixture::KEY, $output, 'The revoked key is not offered.');
            $this->assertStringNotContainsString('mhk_', $output, 'No key\'s text is printed.');
            $this->assertSame(0, $this->stored(IntegrationKey::class)->where('hardware_id', $reader->id)->whereNull('revoked_at')->count(), 'The reader has no key that works.');
            $this->assertSame(1, $this->stored(IntegrationKey::class)->where('hardware_id', $reader->id)->count(), 'No key is made.');
            $stood = $this->stored(Hardware::class)->whereKey($reader->id)->sole();
            $this->assertFalse($this->app->make(HardwareService::class)->factsOf([$stood])[$stood->id]->state->hasWorkingKey());
        }
    }
}
