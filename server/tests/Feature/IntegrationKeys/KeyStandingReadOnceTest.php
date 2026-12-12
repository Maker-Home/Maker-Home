<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Refusal;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;

/**
 * Where a key stands is read once for a request or a job (docs/design.md PRM-12, R71): what its maker
 * holds is read the first time a layer asks and kept for every other, and forgotten when a role changes,
 * when a suspension is saved, when a transaction is rolled back, and when the request or the job ends.
 */
final class KeyStandingReadOnceTest extends IntegrationKeysTestCase
{
    public function test_a_keys_maker_is_read_once_however_many_layers_ask_in_one_request(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);
        $frontend = $this->makeKey($admin['headers'], ['system.callerAddress.state']);
        $headers = [...$this->withKey($frontend['key']), 'MH-Caller-Address' => '198.51.100.24'];
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $headers)->assertStatus(200);
        $roles = 0;
        DB::listen(static function (QueryExecuted $query) use (&$roles): void {
            if (str_starts_with($query->sql, 'select * from "roles"')) {
                $roles++;
            }
        });

        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $headers)->assertStatus(200);

        $this->assertSame(1, $roles, 'The maker\'s roles are read once, though the address step and the key\'s answer both ask.');
    }

    public function test_a_role_ended_in_the_request_is_seen_by_the_next_ask(): void
    {
        $maker = $this->admin();
        $key = $this->keyOf($this->makeKey($maker['headers'], ['system.integrationKey.view'])['id']);
        $keys = $this->app->make(IntegrationKeyService::class);
        $this->assertFalse($keys->standingOf($key)->outlivesMaker);

        $this->assertTrue($this->app->make(RoleGrantService::class)->end($maker['grant'], ActedBy::system()));

        $this->assertTrue($keys->standingOf($key)->outlivesMaker);
    }

    public function test_a_suspension_saved_in_the_request_is_seen_and_one_rolled_back_is_not(): void
    {
        $maker = $this->admin();
        $other = $this->admin();
        $key = $this->keyOf($this->makeKey($maker['headers'], ['system.integrationKey.view'])['id']);
        $keys = $this->app->make(IntegrationKeyService::class);
        $suspensions = $this->app->make(SuspensionRepository::class);
        $this->assertFalse($keys->standingOf($key)->outlivesMaker);

        try {
            DB::transaction(function () use ($suspensions, $maker, $other, $keys, $key): void {
                $this->assertNotInstanceOf(Refusal::class, $suspensions->suspend($maker['person'], 'A test of suspension', ActedBy::person($other['person'])));
                $this->assertTrue($keys->standingOf($key)->outlivesMaker, 'The suspension saved is seen at once.');

                throw new \RuntimeException('Rolled back.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertFalse($keys->standingOf($key)->outlivesMaker, 'The suspension rolled back is not.');
    }

    public function test_what_was_read_is_forgotten_when_the_request_ends_and_when_a_job_ends(): void
    {
        $maker = $this->admin();
        $other = $this->admin();
        $key = $this->keyOf($this->makeKey($maker['headers'], ['system.integrationKey.view'])['id']);
        $keys = $this->app->make(IntegrationKeyService::class);
        $suspensions = $this->app->make(SuspensionRepository::class);

        $this->assertNotInstanceOf(Refusal::class, $suspensions->suspend($maker['person'], 'A test of suspension', ActedBy::person($other['person']), now()->addMinute()->toImmutable()));
        $this->assertTrue($keys->standingOf($key)->outlivesMaker);
        $this->travel(2)->minutes();
        $this->assertTrue($keys->standingOf($key)->outlivesMaker, 'A suspension that ends by itself changes no record, so the read is kept.');
        $this->callOperation('GET', '/api/v1/health')->assertStatus(200);
        $this->assertFalse($keys->standingOf($key)->outlivesMaker, 'A request that ends forgets it.');

        $this->assertNotInstanceOf(Refusal::class, $suspensions->suspend($maker['person'], 'A second test of suspension', ActedBy::person($other['person']), now()->addMinute()->toImmutable()));
        $this->assertTrue($keys->standingOf($key)->outlivesMaker);
        $this->travel(2)->minutes();
        $this->app->make('events')->dispatch(new JobAttempted('sync', new SyncJob($this->app, '{}', 'sync', 'default')));
        $this->assertFalse($keys->standingOf($key)->outlivesMaker, 'A job that ends forgets it.');
    }

    /**
     * A key's record by its public id.
     *
     * @param  string  $id  The key's public id.
     */
    private function keyOf(string $id): IntegrationKey
    {
        $key = $this->app->make(IntegrationKeyService::class)->find($id);
        $this->assertInstanceOf(IntegrationKey::class, $key);

        return $key;
    }
}
