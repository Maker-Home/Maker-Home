<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Permissions\RoleGrantService;
use App\Services\RateLimits\BlockedAddresses;
use App\Support\RateLimits\IpRange;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * What the access check refuses, each answered before any decision so that none says anything about a
 * credential (docs/design.md ACC-8, SEC-7, SEC-10, PRM-12, PRM-14, SEC-17, SEC-28): a key without the
 * permission, or whose maker no longer holds it, is refused naming it; a personal token is refused by its
 * scope; a blocked address is refused; malformed input is refused naming each field. None of them asks
 * whose the credential is or writes a record. An unknown code is a decision, never a refused credential,
 * and a key calling from a new address is answered and the event counted.
 */
final class CheckAccessRefusalsTest extends AccessTestCase
{
    public function test_a_key_without_the_permission_is_refused_naming_it_and_nothing_is_resolved_or_recorded(): void
    {
        $other = $this->makeKey($this->admin()['headers'], ['system.integrationKey.view']);
        $code = $this->codeOf($this->states->inGoodStanding());
        $before = $this->lastRecord();

        $this->check($code, $other['headers'])->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.check.start');

        $this->assertSame(0, $this->codeReads);
        $this->assertSame([], $this->recordsAfter($before));
    }

    public function test_a_key_whose_maker_lost_the_role_is_refused_naming_the_permission(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers']);
        $code = $this->codeOf($this->states->inGoodStanding());
        $this->check($code, $made['headers'])->assertStatus(200)->assertJsonPath('allowed', true);
        $grants = $this->app->make(RoleGrantService::class);
        $ended = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $grants->end($admin['grant'], null)));
        $this->assertTrue($ended);
        $before = $this->lastRecord();
        $asked = $this->codeReads;

        $this->check($code, $made['headers'])->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.check.start');

        $this->assertSame($asked, $this->codeReads);
        $this->assertSame([], $this->recordsAfter($before));
    }

    public function test_a_personal_token_is_refused_by_its_scope(): void
    {
        $admin = $this->admin();
        $personal = $this->callers->withPersonalToken($admin['person']);
        $before = $this->lastRecord();

        $this->check($this->codeOf($this->states->inGoodStanding()), $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->check($this->newCode(), [])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $this->assertSame(0, $this->codeReads);
        $this->assertSame([], $this->recordsAfter($before));
    }

    public function test_a_call_from_a_blocked_address_is_refused_and_writes_no_record(): void
    {
        $admin = $this->admin();
        $reader = $this->makeKey($admin['headers'])['headers'];
        $blocked = '2001:db8:540:'.dechex(random_int(1, 0xFFFF)).'::9';
        $range = IpRange::parse($blocked);
        $this->assertInstanceOf(IpRange::class, $range);
        DB::transaction(fn (): mixed => $this->app->make(BlockedAddresses::class)->block($range, 'Probing.', null, $admin['person']->publicId()));
        $before = $this->lastRecord();

        $this->withServerVariables(['REMOTE_ADDR' => $blocked]);
        $this->check($this->codeOf($this->states->inGoodStanding()), $reader)->assertStatus(403)->assertJsonPath('error.code', 'addressBlocked');

        $this->assertSame(0, $this->codeReads);
        $this->assertSame([], $this->recordsAfter($before));
    }

    public function test_a_key_calling_from_an_address_new_to_it_is_answered_and_the_event_is_counted(): void
    {
        $made = $this->makeKey($this->admin()['headers']);
        $code = $this->codeOf($this->states->inGoodStanding());
        $this->check($code, $made['headers'])->assertStatus(200);
        $this->assertSame(0, $this->newAddressEvents($made['id']));

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:541:'.dechex(random_int(1, 0xFFFF)).'::7']);
        $this->check($code, $made['headers'])->assertStatus(200)->assertJsonPath('allowed', true);

        $this->assertSame(1, $this->newAddressEvents($made['id']));
    }

    public function test_malformed_input_is_refused_naming_each_field_and_any_text_of_the_right_length_is_decided(): void
    {
        $reader = $this->reader();
        $before = $this->lastRecord();

        foreach ([
            ['action', ['credential' => $this->newCode(), 'action' => 'ask']],
            ['action', ['credential' => $this->newCode()]],
            ['credential', ['action' => 'start']],
            ['credential', ['credential' => '', 'action' => 'start']],
            ['credential', ['credential' => '   ', 'action' => 'start']],
            ['credential', ['credential' => str_repeat('x', 513), 'action' => 'start']],
            ['credential', ['credential' => 12345, 'action' => 'start']],
            ['device', ['credential' => $this->newCode(), 'action' => 'start', 'device' => 'front']],
        ] as [$field, $body]) {
            $this->callOperation('POST', '/api/v1/access/check', $body, $reader)->assertStatus(400)
                ->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
        $this->assertSame(0, $this->codeReads);
        $this->assertSame([], $this->recordsAfter($before));

        foreach ([str_repeat('x', 512), 'x', " mhc_\t"] as $text) {
            $this->check($text, $reader)->assertStatus(200)->assertJsonPath('reason', 'credentialUnknown');
        }
        $this->assertCount(3, $this->recordsAfter($before));
    }

    public function test_eleven_unknown_codes_in_a_minute_are_each_answered_and_none_is_a_refused_credential(): void
    {
        $reader = $this->reader();

        for ($i = 0; $i < 11; $i++) {
            $this->check($this->newCode(), $reader)->assertStatus(200)->assertJsonPath('reason', 'credentialUnknown');
        }

        $prefix = implode(':', array_slice(explode(':', $this->address), 0, 4)).'::/64';
        $this->assertSame(0, (int) $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::BadCredential->value)->where('subject', $prefix)->sum('count'));
    }

    public function test_over_the_classs_limit_the_key_is_answered_over_limit_with_the_seconds_to_wait(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::AccessCheck), 2);
        $reader = $this->reader();
        $code = $this->codeOf($this->states->inGoodStanding());
        $this->check($code, $reader)->assertStatus(200);
        $this->check($code, $reader)->assertStatus(200);
        $before = $this->lastRecord();

        $response = $this->check($code, $reader);

        $response->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $this->assertSame([], $this->recordsAfter($before));
        $this->check($code, $this->reader())->assertStatus(200);
    }

    /**
     * How many calls from a new address a key has raised.
     *
     * @param  string  $keyId  The key's id.
     */
    private function newAddressEvents(string $keyId): int
    {
        return (int) $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::KeyNewAddress->value)->where('subject', 'like', $keyId.' %')->sum('count');
    }
}
