<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The operations setHardwareDemonstration and clearHardwareDemonstration (docs/design.md R576, D240,
 * SEC-59, AUD-1): a reader is put in a demonstration by an admin who may manage hardware, with a
 * reauthentication, and taken out with none; the end given is kept, and two hours ahead where none is; an end
 * past a day ahead, or not later than now, and a name of the wrong shape are refused and change nothing;
 * the demonstration ends by itself, with nothing written; each change is one audit entry under the admin;
 * the key's own read, the admins' read and the list answer it; while it lasts every access check from
 * the reader's key is refused; a retired reader and an id that names no hardware are not found.
 */
final class DemonstrationOperationsTest extends HardwareTestCase
{
    public function test_the_state_read_answers_none_before_the_demonstration_during_it_and_after_it_ends_by_itself(): void
    {
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);
        $this->assertNull($this->state($made)->json('hardware.demonstration'));
        $endsAt = CarbonImmutable::now('UTC')->addMinutes(30)->startOfSecond();

        $set = $this->demonstrate($made['id'], ['name' => 'laserFree', 'endsAt' => $endsAt->format('Y-m-d\TH:i:s\Z')], $admin['headers']);

        $set->assertStatus(200)->assertJsonPath('demonstration.name', 'laserFree');
        $during = $this->state($made);
        $this->assertSame('laserFree', $during->json('hardware.demonstration.name'));
        $this->assertSame($endsAt->getTimestamp(), strtotime((string) $during->json('hardware.demonstration.endsAt')));
        $this->assertStringContainsString('"demonstration":{"name":"laserFree","endsAt":"', (string) $during->getContent());
        $read = $this->callOperation('GET', '/api/v1/hardware/'.$made['id'], headers: $admin['headers'])->assertStatus(200);
        $this->assertSame($during->json('hardware.demonstration'), $read->json('demonstration'));
        $listed = $this->callOperation('GET', '/api/v1/hardware?limit=200', headers: $admin['headers'])->assertStatus(200);
        $item = array_values(array_filter((array) $listed->json('items'), static fn (array $key): bool => $key['id'] === $made['id']));
        $this->assertSame($during->json('hardware.demonstration'), $item[0]['demonstration'] ?? null);
        $entries = $this->changesAfterSetUp($made['id']);

        $this->travel(31)->minutes();

        $this->assertNull($this->state($made)->json('hardware.demonstration'));
        $this->assertNull($this->callOperation('GET', '/api/v1/hardware/'.$made['id'], headers: $admin['headers'])->json('demonstration'));
        $this->assertSame($entries, $this->changesAfterSetUp($made['id']), 'Its end writes nothing.');
        $this->assertSame('laserFree', DB::table('hardware')->where('public_id', $made['id'])->value('demonstration_name'), 'The columns stay; the clock ends it.');
    }

    public function test_with_no_end_given_it_ends_as_many_minutes_ahead_as_the_setting_says(): void
    {
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);
        $before = CarbonImmutable::now('UTC');

        $set = $this->demonstrate($made['id'], ['name' => 'frontDoor'], $admin['headers'])->assertStatus(200);

        $ends = CarbonImmutable::parse((string) $set->json('demonstration.endsAt'));
        $this->assertSame(IntegrationKeySettings::DEFAULT_DEMONSTRATION_MINUTES, 120);
        $this->assertEqualsWithDelta($before->addHours(2)->getTimestamp(), $ends->getTimestamp(), 5);
        $this->travel(119)->minutes();
        $this->assertSame('frontDoor', $this->state($made)->json('hardware.demonstration.name'));
        $this->travel(2)->minutes();
        $this->assertNull($this->state($made)->json('hardware.demonstration'));
    }

    public function test_setting_asks_a_reauthentication_and_clearing_asks_none(): void
    {
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);
        $this->demonstrate($made['id'], ['name' => 'printer'], $admin['headers'])->assertStatus(200);
        $entries = $this->changesAfterSetUp($made['id']);
        $this->reauthentications->given = false;

        $this->demonstrate($made['id'], ['name' => 'classInSession'], $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame('printer', $this->state($made)->json('hardware.demonstration.name'));
        $this->assertSame($entries, $this->changesAfterSetUp($made['id']));

        $this->clear($made['id'], $admin['headers'])->assertStatus(200)->assertJsonPath('demonstration', null);
        $this->assertNull($this->state($made)->json('hardware.demonstration'));
        $this->assertSame($entries + 1, $this->changesAfterSetUp($made['id']));
    }

    public function test_each_change_is_one_audit_entry_under_the_admin_and_clearing_none_writes_nothing(): void
    {
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);
        $this->clear($made['id'], $admin['headers'])->assertStatus(200);
        $this->assertSame(0, $this->changesAfterSetUp($made['id']), 'Clearing a key in none writes nothing.');

        $this->demonstrate($made['id'], ['name' => 'ownWords'], $admin['headers'])->assertStatus(200);
        $this->demonstrate($made['id'], ['name' => 'laserOutOfService'], $admin['headers'])->assertStatus(200);
        $this->clear($made['id'], $admin['headers'])->assertStatus(200);
        $this->clear($made['id'], $admin['headers'])->assertStatus(200);

        $this->assertSame(3, $this->changesAfterSetUp($made['id']));
        $entry = DB::table('audit_entries')->where('record_type', 'hardware')->where('record_public_id', $made['id'])->where('action', 'updated')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame($admin['personId'], $entry->actor_person_id);
        $fields = array_map(static fn (array $change): string => (string) $change['field'], array_filter((array) json_decode((string) $entry->changes, true), 'is_array'));
        $this->assertContains('demonstrationName', $fields);
        $this->assertContains('demonstrationEndsAt', $fields);
    }

    public function test_an_end_past_a_day_or_not_later_than_now_and_a_name_of_the_wrong_shape_are_refused_and_change_nothing(): void
    {
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $at = static fn (CarbonImmutable $moment): string => $moment->format('Y-m-d\TH:i:s\Z');
        $cases = [
            'an end past a day ahead' => [['name' => 'frontDoor', 'endsAt' => $at($now->addDay()->addMinutes(2))], 'endsAt'],
            'an end before now' => [['name' => 'frontDoor', 'endsAt' => $at($now->subMinute())], 'endsAt'],
            'an end that is no moment' => [['name' => 'frontDoor', 'endsAt' => 'soon'], 'endsAt'],
            'a name that begins with a digit' => [['name' => '1frontDoor'], 'name'],
            'a name with a space' => [['name' => 'front door'], 'name'],
            'a name of 33 characters' => [['name' => 'f'.str_repeat('a', 32)], 'name'],
            'an empty name' => [['name' => ''], 'name'],
            'no name' => [[], 'name'],
            'a name that is a list' => [['name' => ['frontDoor']], 'name'],
        ];
        foreach ($cases as $case => [$body, $field]) {
            $refused = $this->demonstrate($made['id'], $body, $admin['headers']);

            $refused->assertStatus(400)->assertJsonPath('error.code', 'malformed');
            $this->assertArrayHasKey($field, (array) $refused->json('error.fields'), $case);
        }
        $this->demonstrate($made['id'], ['name' => 'frontDoor', 'inService' => true], $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->demonstrate($made['id'], ['name' => 'f'.str_repeat('a', 31), 'endsAt' => $at($now->addDay()->subMinute())], $admin['headers'])->assertStatus(200);

        $this->assertSame(1, $this->changesAfterSetUp($made['id']), 'Only the last, which it takes.');
    }

    public function test_who_may_not_manage_hardware_is_refused_and_so_is_a_key(): void
    {
        $maker = $this->manager();
        $made = $this->reader($maker['headers']);
        $viewer = $this->admin([Area::Access->value => Level::View]);
        $member = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken();
        $path = '/api/v1/hardware/'.$made['id'].'/demonstration';

        foreach ([['PUT', ['name' => 'frontDoor']], ['DELETE', null]] as [$method, $body]) {
            $this->callOperation($method, $path, $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
            $this->callOperation($method, $path, $body, $viewer['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.hardware.manage');
            $this->callOperation($method, $path, $body, $member['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation($method, $path, $body, $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
            $this->callOperation($method, $path, $body, $this->withKey($made['key']))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertSame(0, $this->changesAfterSetUp($made['id']));
    }

    public function test_a_retired_reader_and_an_id_that_names_no_hardware_are_not_found(): void
    {
        $admin = $this->manager();
        $retired = $this->reader($admin['headers']);
        $person = $this->app->make(PersonFixture::class)->person();
        $this->callOperation('DELETE', '/api/v1/hardware/'.$retired['id'], headers: $admin['headers'])->assertStatus(200);
        $entries = $this->hardwareEntries($retired['id'], 'updated');

        $this->demonstrate($retired['id'], ['name' => 'frontDoor'], $admin['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->clear($retired['id'], $admin['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $unknown = $this->demonstrate($this->ids->next()->value, ['name' => 'frontDoor'], $admin['headers'])->assertStatus(404);
        $someone = $this->demonstrate($person->public_id, ['name' => 'frontDoor'], $admin['headers'])->assertStatus(404);
        $this->assertSame($unknown->json('error'), $someone->json('error'), 'Another person\'s id is answered as one that does not exist.');
        $this->assertSame($entries, $this->hardwareEntries($retired['id'], 'updated'));
    }

    public function test_the_access_check_from_a_reader_in_a_demonstration_is_refused_and_after_it_is_asked(): void
    {
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);
        $check = fn (): string => (string) $this->callOperation('POST', '/api/v1/access/check', ['credential' => 'sample-scanned-code', 'action' => 'start'], $this->withKey($made['key']))->assertStatus(200)->json('reason');

        $this->demonstrate($made['id'], ['name' => 'frontDoor'], $admin['headers'])->assertStatus(200);
        $during = $check();
        $this->clear($made['id'], $admin['headers'])->assertStatus(200);
        $after = $check();

        $this->assertSame('keyInDemonstration', $during);
        $this->assertNotSame('keyInDemonstration', $after);
    }

    public function test_the_answers_are_not_stored(): void
    {
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);

        foreach ([$this->demonstrate($made['id'], ['name' => 'frontDoor'], $admin['headers']), $this->clear($made['id'], $admin['headers'])] as $answer) {
            $answer->assertStatus(200);
            $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        }
    }

    /**
     * Put a reader in a demonstration, through the operation.
     *
     * @param  string  $id  The reader's id.
     * @param  array<string, mixed>  $body  What is sent.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function demonstrate(string $id, array $body, array $as): TestResponse
    {
        return $this->callOperation('PUT', '/api/v1/hardware/'.$id.'/demonstration', $body, $as);
    }

    /**
     * Take a reader out of a demonstration, through the operation.
     *
     * @param  string  $id  The reader's id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function clear(string $id, array $as): TestResponse
    {
        return $this->callOperation('DELETE', '/api/v1/hardware/'.$id.'/demonstration', headers: $as);
    }

    /**
     * The read of the reader's key of its own state.
     *
     * @param  array{id: string, key: string}  $made  The reader.
     * @return TestResponse<Response>
     */
    private function state(array $made): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->withKey($made['key']))->assertStatus(200);
    }

    /**
     * How many changes the trail holds of a reader since it was set up: the hand-in of its code is the
     * one entry before them.
     *
     * @param  string  $id  The reader's id.
     */
    private function changesAfterSetUp(string $id): int
    {
        return $this->hardwareEntries($id, 'updated') - 1;
    }
}
