<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\Permission;
use Illuminate\Support\Facades\DB;

/**
 * The operation testProvider (docs/design.md ADM-4, INT-11): the provider's own test with its settings as
 * saved, in any state; one that throws has not passed and its fault is recorded; a repeat with the same
 * idempotency key is answered with the first answer and runs nothing again.
 */
final class TestProviderTest extends IntegrationsTestCase
{
    public function test_the_providers_own_test_runs_with_its_settings_as_saved_before_it_is_enabled(): void
    {
        $provider = $this->provider($this->placeProvider());
        [$adminId, $as] = $this->person([Permission::SystemProviderManage, Permission::SystemProviderChangeKeys]);
        $this->permissions->reach($adminId, $provider->id);

        $before = $this->callOperation('POST', '/api/v1/providers/'.$provider->id->value.'/tests', headers: $as);
        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/settings', ['settings' => ['signingSecret' => 'tested-secret']], $as)->assertStatus(200);
        $after = $this->callOperation('POST', '/api/v1/providers/'.$provider->id->value.'/tests', headers: $as);

        $before->assertStatus(200)->assertExactJson(['passed' => false, 'detail' => 'No signing secret is set.']);
        $after->assertStatus(200)->assertExactJson(['passed' => true, 'detail' => 'The signing secret is set.']);
        $this->assertSame('no-store', $after->headers->get('Cache-Control'));
        $this->assertSame('off', DB::table('providers')->where('public_id', $provider->id->value)->value('state'));
    }

    public function test_a_provider_that_throws_has_not_passed_its_fault_is_recorded_and_a_repeat_runs_nothing_again(): void
    {
        $name = $this->placeProvider();
        $provider = $this->provider($name);
        $this->script->misbehave($name, 'selfTest', 'throw');
        [$adminId, $as] = $this->person([Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $provider->id);
        $key = ['Idempotency-Key' => 'test-provider-'.$this->ids->next()->value];

        $first = $this->callOperation('POST', '/api/v1/providers/'.$provider->id->value.'/tests', headers: [...$as, ...$key]);
        $repeat = $this->callOperation('POST', '/api/v1/providers/'.$provider->id->value.'/tests', headers: [...$as, ...$key]);

        $first->assertStatus(200)->assertJsonPath('passed', false);
        $this->assertSame($first->getContent(), $repeat->getContent());
        $this->assertStringNotContainsString('must not reach', (string) $first->getContent());
        $recordId = DB::table('providers')->where('public_id', $provider->id->value)->value('id');
        $this->assertSame(1, DB::table('provider_faults')->where('provider_id', $recordId)->count());
    }

    public function test_another_persons_provider_is_not_found_and_an_undeclared_field_is_refused(): void
    {
        $provider = $this->provider($this->placeProvider());
        [$adminId, $as] = $this->person([Permission::SystemProviderManage]);
        [, $other] = $this->person([Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $provider->id);

        $this->callOperation('POST', '/api/v1/providers/'.$provider->id->value.'/tests', headers: $other)->assertStatus(404);
        $this->callOperation('POST', '/api/v1/providers/'.$provider->id->value.'/tests', ['deep' => true], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['deep']]]);
    }
}
