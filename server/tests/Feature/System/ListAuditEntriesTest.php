<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SettingType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;

/**
 * The operation listAuditEntries (docs/design.md AUD-7, AUD-9): a record's history field by field,
 * newest first, a page at a time; before and after always present and null where there is nothing to
 * show; a sensitive field's kept-apart values to nobody while no question governs them, and a secret's
 * never; narrowed by time, kind, operation, request and key.
 */
final class ListAuditEntriesTest extends SystemTestCase
{
    public function test_a_records_history_comes_newest_first_with_who_and_from_where_a_page_at_a_time(): void
    {
        $setting = $this->declareSetting(SettingType::Integer, 0);
        [$adminId, $as] = $this->person([Permission::SystemSettingManage, Permission::SystemAuditView]);
        $this->permissions->reachSetting($adminId, $setting->name);
        foreach ([1, 2, 3] as $value) {
            $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => $value], $as)->assertStatus(200);
        }
        $recordId = (string) DB::table('settings')->where('name', $setting->name)->value('public_id');

        $first = $this->callOperation('GET', '/api/v1/auditEntries?recordKind=setting&recordId='.$recordId.'&limit=2', headers: $as);
        $second = $this->callOperation('GET', '/api/v1/auditEntries?recordKind=setting&recordId='.$recordId.'&limit=2&cursor='.$first->json('nextCursor'), headers: $as);

        $first->assertStatus(200);
        $entries = [...(array) $first->json('items'), ...(array) $second->json('items')];
        $this->assertNull($second->json('nextCursor'));
        $this->assertSame(['3', '2', '1'], array_map(static fn (array $entry): string => self::change($entry, 'value')['after'], $entries));
        $this->assertSame(['after' => '1', 'auditClass' => 'ordinary', 'before' => null, 'field' => 'value'], self::change($entries[2], 'value'));
        $this->assertSame('2', self::change($entries[0], 'value')['before']);
        $newest = $entries[0];
        $this->assertSame(['kind' => 'person', 'personId' => $adminId->value, 'integrationKeyId' => null, 'forPersonId' => null, 'cause' => null], $newest['actor']);
        $this->assertSame(['kind' => 'token', 'scope' => 'everything'], $newest['credential']);
        $this->assertSame('setSetting', $newest['operationId']);
        $this->assertSame(['kind' => 'setting', 'id' => $recordId], $newest['record']);
        $this->assertSame('none', $newest['from']['vouchedBy']);
        $this->assertNotNull($newest['requestId']);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
    }

    public function test_a_secret_never_shows_and_no_sensitive_value_is_shown_while_no_question_governs_it(): void
    {
        AuditTestTables::ensure();
        $tag = $this->ids->next()->value;
        [, $as] = $this->person([Permission::SystemAuditView]);
        $actor = FakeActorContext::person($this->ids->next()->value);
        $thing = $this->app->make(ActorContext::class)->actingAs($actor, static fn (): AuditedThing => DB::transaction(
            static fn (): AuditedThing => Things::create(['name' => 'kept '.$tag, 'contact_email' => 'kept-'.$tag.'@example.org', 'secret_hash' => 'hash-'.$tag]),
        ));
        $this->assertSame(1, DB::table('audit_sensitive_values')->where('record_public_id', $thing->public_id)->count());

        $response = $this->callOperation('GET', '/api/v1/auditEntries?actorPersonId='.$actor->personId, headers: $as);

        $response->assertStatus(200);
        /** @var list<array<string, mixed>> $items */
        $items = $response->json('items');
        $this->assertCount(1, $items);
        $this->assertSame('kept '.$tag, self::change($items[0], 'name')['after']);
        $this->assertSame(['after' => null, 'auditClass' => 'sensitive', 'before' => null, 'field' => 'contactEmail'], self::change($items[0], 'contactEmail'));
        $this->assertSame(['after' => null, 'auditClass' => 'secret', 'before' => null, 'field' => 'secretHash'], self::change($items[0], 'secretHash'));
        $this->assertStringNotContainsString('kept-'.$tag.'@example.org', (string) $response->getContent());
        $this->assertStringNotContainsString('hash-'.$tag, (string) $response->getContent());
        $this->assertSame([], $this->permissions->asked, 'No permission question is asked that the permission function is not written for.');
    }

    public function test_entries_are_found_by_time_with_z_or_an_offset(): void
    {
        $setting = $this->declareSetting(SettingType::Integer, 0);
        [$adminId, $as] = $this->person([Permission::SystemSettingManage, Permission::SystemAuditView]);
        $this->permissions->reachSetting($adminId, $setting->name);
        $now = CarbonImmutable::now()->startOfSecond();
        foreach ([-10 => 1, 0 => 2, 10 => 3] as $minutes => $value) {
            $this->travelTo($now->addMinutes($minutes));
            $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => $value], $as)->assertStatus(200);
        }
        $this->travelTo($now->addMinutes(11));
        $recordId = (string) DB::table('settings')->where('name', $setting->name)->value('public_id');
        $base = '/api/v1/auditEntries?recordKind=setting&recordId='.$recordId;
        $zone = new \DateTimeZone('-05:00');

        $inZ = $this->callOperation('GET', $base.'&from='.$now->subMinutes(5)->utc()->format('Y-m-d\TH:i:s\Z').'&to='.$now->addMinutes(5)->utc()->format('Y-m-d\TH:i:s\Z'), headers: $as);
        $inOffset = $this->callOperation('GET', $base.'&from='.urlencode($now->subMinutes(5)->setTimezone($zone)->format('Y-m-d\TH:i:sP')).'&to='.urlencode($now->addMinutes(5)->setTimezone($zone)->format('Y-m-d\TH:i:sP')), headers: $as);
        $fromOnly = $this->callOperation('GET', $base.'&from='.urlencode($now->subMinutes(5)->setTimezone($zone)->format('Y-m-d\TH:i:sP')), headers: $as);
        $toOnly = $this->callOperation('GET', $base.'&to='.$now->subMinutes(5)->utc()->format('Y-m-d\TH:i:s\Z'), headers: $as);

        $values = static fn (TestResponse $response): array => array_map(static fn (array $entry): string => (string) self::change($entry, 'value')['after'], (array) $response->json('items'));
        $this->assertSame(['2'], $values($inZ->assertStatus(200)));
        $this->assertSame(['2'], $values($inOffset->assertStatus(200)));
        $this->assertSame(['3', '2'], $values($fromOnly->assertStatus(200)));
        $this->assertSame(['1'], $values($toOnly->assertStatus(200)));
    }

    public function test_entries_are_narrowed_by_kind_operation_request_and_integration_key(): void
    {
        $setting = $this->declareSetting(SettingType::Integer, 0);
        [$adminId, $as] = $this->person([Permission::SystemSettingManage, Permission::SystemAuditView]);
        $this->permissions->reachSetting($adminId, $setting->name);
        $requestIds = [];
        foreach ([1, 2, 3] as $value) {
            $requestIds[] = (string) $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => $value], $as)->assertStatus(200)->headers->get('MH-Request-Id');
        }
        $recordId = (string) DB::table('settings')->where('name', $setting->name)->value('public_id');
        $base = '/api/v1/auditEntries?recordKind=setting&recordId='.$recordId;
        $count = fn (string $query): int => count((array) $this->callOperation('GET', $base.$query, headers: $as)->assertStatus(200)->json('items'));

        $this->assertSame(3, $count('&kind=change'));
        $this->assertSame(0, $count('&kind=signIn'));
        $this->assertSame(3, $count('&operationId=setSetting'));
        $this->assertSame(0, $count('&operationId=patchSetting'));
        $this->assertSame(0, $count('&integrationKeyId='.$this->ids->next()->value));
        $byRequest = $this->callOperation('GET', $base.'&requestId='.$requestIds[1], headers: $as)->assertStatus(200);
        $this->assertSame([$requestIds[1]], array_column((array) $byRequest->json('items'), 'requestId'));
        $this->assertSame('2', self::change((array) $byRequest->json('items.0'), 'value')['after']);
    }

    public function test_a_cursor_this_list_did_not_give_and_an_undeclared_field_are_refused(): void
    {
        [, $as] = $this->person([Permission::SystemAuditView]);

        $this->callOperation('GET', '/api/v1/auditEntries?cursor=notOne', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/auditEntries?cursor='.$this->cursorOfAnotherList(), headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/auditEntries?personId='.$this->ids->next()->value, headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['personId']]]);
        $this->callOperation('GET', '/api/v1/auditEntries?kind=everything', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['kind']]]);
    }

    public function test_another_persons_id_in_a_filter_finds_only_what_that_person_did(): void
    {
        [, $as] = $this->person([Permission::SystemAuditView]);

        $this->callOperation('GET', '/api/v1/auditEntries?actorPersonId='.$this->ids->next()->value, headers: $as)
            ->assertStatus(200)->assertExactJson(['items' => [], 'nextCursor' => null]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [, $plain] = $this->person([Permission::SystemSettingView]);
        [, $personal] = $this->person([Permission::SystemAuditView], TokenScope::PersonalToken);

        $this->callOperation('GET', '/api/v1/auditEntries')->assertStatus(401);
        $this->callOperation('GET', '/api/v1/auditEntries', headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/auditEntries', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    /**
     * A cursor the settings list gave out.
     */
    private function cursorOfAnotherList(): string
    {
        [, $as] = $this->person([Permission::SystemSettingView]);
        $cursor = $this->callOperation('GET', '/api/v1/settings?limit=1', headers: $as)->assertStatus(200)->json('nextCursor');
        $this->assertIsString($cursor);

        return $cursor;
    }

    /**
     * One field's change in an entry as answered.
     *
     * @param  array<string, mixed>  $entry  The entry.
     * @param  string  $field  The field.
     * @return array<string, mixed>
     */
    private static function change(array $entry, string $field): array
    {
        /** @var list<array<string, mixed>> $changes */
        $changes = $entry['changes'];
        foreach ($changes as $change) {
            if ($change['field'] === $field) {
                ksort($change);

                return $change;
            }
        }
        self::fail("The entry has no change of {$field}.");
    }
}
