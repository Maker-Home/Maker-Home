<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\IntegrationKeyVerifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a key's program last said of itself (docs/design.md INT-14, API-22): the first product of the
 * `User-Agent` of a call with a key is kept with the stamp of that call, at most once every ten seconds and with no
 * audit entry, and a key's read and the list show it; a header that states nothing that fits is kept as
 * none and the call is answered all the same; a call at the token address keeps its client too.
 */
final class StatedClientsTest extends IntegrationKeysTestCase
{
    public function test_a_name_with_a_version_is_kept_and_shown_and_null_before_any_call(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $this->read($admin['headers'], $made['id'])->assertJsonPath('clientName', null)->assertJsonPath('clientVersion', null)->assertJsonPath('lastUsedAt', null);

        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->withKey($made['key']), 'User-Agent' => 'makerhome-reader/1.4.0 (bench)'])->assertStatus(200);

        $this->read($admin['headers'], $made['id'])->assertJsonPath('clientName', 'makerhome-reader')->assertJsonPath('clientVersion', '1.4.0');
        $listed = $this->callOperation('GET', '/api/v1/integrationKeys?limit=200', headers: $admin['headers'])->assertStatus(200);
        $item = array_values(array_filter((array) $listed->json('items'), static fn (array $key): bool => $key['id'] === $made['id']));
        $this->assertSame(['makerhome-reader', '1.4.0'], [$item[0]['clientName'] ?? null, $item[0]['clientVersion'] ?? null]);
    }

    public function test_a_name_alone_is_kept_with_no_version(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);

        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->withKey($made['key']), 'User-Agent' => 'sampleProgram'])->assertStatus(200);

        $this->read($admin['headers'], $made['id'])->assertJsonPath('clientName', 'sampleProgram')->assertJsonPath('clientVersion', null);
    }

    public function test_a_header_that_states_nothing_that_fits_is_kept_as_none_and_the_call_is_answered(): void
    {
        $admin = $this->admin();
        foreach ([
            'empty' => '',
            'too long' => str_repeat('n', 65).'/1.0',
            'a version too long' => 'sample/'.str_repeat('9', 33),
            'a mark a token may not hold' => 'sam"ple/1.0',
        ] as $case => $header) {
            $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);

            $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->withKey($made['key']), 'User-Agent' => $header])->assertStatus(200);

            $read = $this->read($admin['headers'], $made['id']);
            $this->assertNotNull($read->json('lastUsedAt'), $case);
            $this->assertSame([null, null], [$read->json('clientName'), $read->json('clientVersion')], $case);
        }
        $missing = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $this->assertNotNull($this->app->make(IntegrationKeyVerifier::class)->verify($missing['key'], $this->address, null));
        $this->read($admin['headers'], $missing['id'])->assertJsonPath('clientName', null)->assertJsonPath('clientVersion', null);
        $this->assertNotNull($this->read($admin['headers'], $missing['id'])->json('lastUsedAt'));
    }

    public function test_two_calls_in_ten_seconds_write_once_and_a_call_writes_no_audit_entry(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $this->travelTo(now()->startOfMinute());
        $entries = DB::table('audit_entries')->count();

        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->withKey($made['key']), 'User-Agent' => 'sample/1.0'])->assertStatus(200);
        $this->travel(9)->seconds();
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->withKey($made['key']), 'User-Agent' => 'sample/2.0'])->assertStatus(200);

        $this->assertSame($entries, DB::table('audit_entries')->count(), 'A call writes no audit entry.');
        $this->read($admin['headers'], $made['id'])->assertJsonPath('clientVersion', '1.0');
        $this->travel(1)->seconds();
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->withKey($made['key']), 'User-Agent' => 'sample/2.0'])->assertStatus(200);
        $this->read($admin['headers'], $made['id'])->assertJsonPath('clientVersion', '2.0');
        $this->assertSame(1, DB::table('key_activity')->join('integration_keys', 'integration_keys.id', '=', 'key_activity.integration_key_id')->where('integration_keys.public_id', $made['id'])->count());
    }

    public function test_a_call_at_the_token_address_keeps_its_client_too(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);

        $this->call('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => 'none', 'client_secret' => 'none', 'refresh_token' => 'none'], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_MH_INTEGRATION_KEY' => $made['key'],
            'HTTP_USER_AGENT' => 'sampleFrontend/3.1',
        ]);

        $this->read($admin['headers'], $made['id'])->assertJsonPath('clientName', 'sampleFrontend')->assertJsonPath('clientVersion', '3.1');
    }

    /**
     * Read a key as an admin.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  string  $id  The key's id.
     * @return TestResponse<Response>
     */
    private function read(array $as, string $id): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/integrationKeys/'.$id, headers: $as)->assertStatus(200);
    }
}
