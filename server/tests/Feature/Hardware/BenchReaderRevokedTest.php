<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use Database\Fixtures\AccessBenchFixture;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Tests\TestRun;

/**
 * A later load of the samples where an admin revoked the bench reader's key (docs/design.md ACC-4, D209),
 * in a database of its own made for this test and dropped after it, since the bench reader of the run's
 * own database is the one other tests read. A revoke is an admin's own act, so each later load leaves
 * the reader exactly as it is, makes no key, starts no set-up code, says so, and ends well.
 *
 * The test boots again on that database once it is made, so that every service and every test double
 * its bases bind speaks to it from the first.
 */
final class BenchReaderRevokedTest extends HardwareTestCase
{
    /** The database of this test's own that the application boots on; null for the run's. */
    private ?string $own = null;

    /**
     * Boot the application, on this test's own database once it is made.
     */
    #[\Override]
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        if ($this->own !== null) {
            $config = $app->make('config');
            $config->set('database.connections.'.$config->string('database.default').'.database', $this->own);
        }

        return $app;
    }

    public function test_loads_after_the_bench_readers_key_was_revoked_leave_the_reader_as_it_is_and_end_well(): void
    {
        $name = TestRun::current()->name.'b';
        $guard = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname=postgres',
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $guard->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$name]);
        try {
            [$exit, $output] = $this->runCommand('mh:db:create', ['name' => $name]);
            $this->assertSame(0, $exit, $output);
            $this->tearDown();
            $this->own = $name;
            $this->setUp();
            $this->assertSame($name, DB::connection()->getDatabaseName());

            [$exit, $output] = $this->runCommand('mh:db:load-samples');
            $this->assertSame(0, $exit, $output);
            $this->assertStringContainsString(AccessBenchFixture::KEY, $output);
            $keys = $this->app->make(IntegrationKeyService::class);
            $known = $keys->liveKeyOf(AccessBenchFixture::KEY);
            $this->assertInstanceOf(IntegrationKey::class, $known);
            $reader = $this->app->make(HardwareService::class)->ofKey($known);
            $this->assertInstanceOf(Hardware::class, $reader);

            $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$reader->public_id.'/key', headers: $this->manager()['headers'])->assertStatus(200)->assertJsonPath('state', 'revoked');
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
                $this->assertNull($stood->set_up_fingerprint, 'No set-up code is started.');
                $this->assertNull($stood->set_up_expires_at);
                $this->assertFalse($this->app->make(HardwareService::class)->factsOf([$stood])[$stood->id]->state->hasWorkingKey());
            }
        } finally {
            DB::disconnect();
            $guard->exec('DROP DATABASE IF EXISTS "'.$name.'" WITH (FORCE)');
        }
    }
}
