<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\ActorContext;
use App\Contracts\People\PersonMerger;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Enums\SettingType;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\Audit\AuditPath;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Settings\SettingsStore;
use App\Support\Audit\Actor;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Settings\SettingView;
use Carbon\CarbonImmutable;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\ApiTestCase;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\Support\Lists\OrganizationDays;

/**
 * The operation listAuditEntries (docs/design.md AUD-7, AUD-9): a record's history field by field,
 * newest first, a page at a time; before and after always present and null where there is nothing to
 * show; a sensitive field's kept-apart values to whoever may see that field on its person, by its
 * visibility class, and to nobody else, and a secret's never; narrowed by time, type, operation, request,
 * key and the person the entries are about.
 */
final class ListAuditEntriesTest extends SystemTestCase
{
    public function test_a_records_history_comes_newest_first_with_who_and_from_where_a_page_at_a_time(): void
    {
        $setting = $this->declareSetting(SettingType::Integer, 0);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit, Permission::SystemAuditEntryView]);
        $this->permissions->authorizeSetting($adminId, $setting->name);
        foreach ([1, 2, 3] as $value) {
            $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => $value], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);
        }
        $recordId = (string) DB::table('settings')->where('name', $setting->name)->value('public_id');

        $first = $this->callOperation('GET', '/api/v1/auditEntries?recordType=setting&recordId='.$recordId.'&limit=2', headers: $as);
        $second = $this->callOperation('GET', '/api/v1/auditEntries?recordType=setting&recordId='.$recordId.'&limit=2&cursor='.$first->json('nextCursor'), headers: $as);

        $first->assertStatus(200);
        $entries = [...(array) $first->json('items'), ...(array) $second->json('items')];
        $this->assertNull($second->json('nextCursor'));
        $this->assertSame(['3', '2', '1'], array_map(static fn (array $entry): string => self::change($entry, 'value')['after'], $entries));
        $this->assertSame(['after' => '1', 'auditClass' => 'ordinary', 'before' => null, 'field' => 'value'], ApiTestCase::withoutTags(self::change($entries[2], 'value')));
        $this->assertSame('2', self::change($entries[0], 'value')['before']);
        $newest = $entries[0];
        $this->assertSame(['type' => 'person', 'person' => ['id' => $adminId->value, 'name' => $adminId->value], 'integrationKey' => null, 'forPerson' => null, 'cause' => null], ApiTestCase::withoutTags($newest['actor']), 'A person not on file is named by their id.');
        $this->assertSame(['type' => 'token', 'scopes' => ['everything'], 'personalToken' => null], ApiTestCase::withoutTags($newest['credential']), 'A browser\'s session names no personal token.');
        $this->assertSame('setSetting', $newest['operationId']);
        $this->assertSame(['type' => 'setting', 'id' => $recordId, 'name' => $setting->name, 'parent' => null], ApiTestCase::withoutTags($newest['record']));
        $this->assertSame('none', $newest['from']['vouchedBy']);
        $this->assertNotNull($newest['requestId']);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
    }

    public function test_a_secret_never_shows_and_a_sensitive_value_that_is_no_persons_field_is_shown_to_nobody(): void
    {
        AuditTestTables::ensure();
        $tag = $this->ids->next()->value;
        [, $as] = $this->person([Permission::SystemAuditEntryView]);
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
        $this->assertSame(['after' => null, 'auditClass' => 'sensitive', 'before' => null, 'field' => 'contactEmail'], ApiTestCase::withoutTags(self::change($items[0], 'contactEmail')));
        $this->assertSame(['after' => null, 'auditClass' => 'secret', 'before' => null, 'field' => 'secretHash'], ApiTestCase::withoutTags(self::change($items[0], 'secretHash')));
        $this->assertStringNotContainsString('kept-'.$tag.'@example.org', (string) $response->getContent());
        $this->assertStringNotContainsString('hash-'.$tag, (string) $response->getContent());
        $this->assertSame([], $this->permissions->asked, 'No record question is asked of the permission function.');
    }

    public function test_a_persons_sensitive_fields_are_read_by_whoever_may_see_each_field_on_them_and_by_nobody_else(): void
    {
        $actor = FakeActorContext::person($this->ids->next()->value);
        $person = $this->app->make(ActorContext::class)->actingAs($actor, fn (): Person => $this->app->make(PersonFixture::class)->person(30));
        $personId = PublicId::fromText($person->public_id);
        $this->assertInstanceOf(PublicId::class, $personId);
        [$ageReaderId, $ageReader] = $this->person([Permission::SystemAuditEntryView]);
        $this->permissions->see($ageReaderId, $personId, VisibilityClass::Private);
        [$profileReaderId, $profileReader] = $this->person([Permission::SystemAuditEntryView]);
        $this->permissions->see($profileReaderId, $personId, VisibilityClass::Profile);
        [$addressReaderId, $addressReader] = $this->person([Permission::SystemAuditEntryView]);
        $this->permissions->see($addressReaderId, $personId, VisibilityClass::Profile, VisibilityClass::Private);
        [, $auditOnly] = $this->person([Permission::SystemAuditEntryView]);
        $read = fn (array $as): array => $this->madeBy($actor->personId, $as);

        $byAge = $read($ageReader);
        $byProfile = $read($profileReader);
        $byAddress = $read($addressReader);
        $byNobody = $read($auditOnly);

        $this->assertNull($byAge['person']['displayName']['after'], 'An earlier display name is read as the legal name is, by who may see the profile.');
        $this->assertSame($person->display_name, $byProfile['person']['displayName']['after']);
        $this->assertNull($byAge['person']['legalName']['after'], 'The legal name is read by who may see the profile.');
        $this->assertSame($person->legal_name, $byProfile['person']['legalName']['after']);
        $this->assertSame($person->date_of_birth, $byAge['person']['dateOfBirth']['after']);
        $this->assertNull($byAge['contactPoint']['value']['after']);
        $this->assertNull($byProfile['person']['dateOfBirth']['after']);
        $this->assertStringStartsWith('person-', (string) $byProfile['contactPoint']['value']['after'], 'An address that is not the sign-in address is read by who may see the profile.');
        $this->assertStringStartsWith('person-', (string) $byAddress['contactPoint']['value']['after']);
        $this->assertSame($person->display_name, $byAddress['person']['displayName']['after']);
        foreach (['displayName', 'legalName', 'dateOfBirth'] as $field) {
            $this->assertSame(['after' => null, 'auditClass' => 'sensitive', 'before' => null, 'field' => $field], ApiTestCase::withoutTags($byNobody['person'][$field]));
        }
        $this->assertNull($byNobody['contactPoint']['value']['after']);
    }

    public function test_the_sign_in_address_is_read_only_by_who_may_see_the_sign_in_class_too(): void
    {
        $actor = FakeActorContext::person($this->ids->next()->value);
        $person = $this->app->make(ActorContext::class)->actingAs($actor, fn (): Person => $this->app->make(PersonFixture::class)->withSignIn(30));
        $personId = PublicId::fromText($person->public_id);
        $this->assertInstanceOf(PublicId::class, $personId);
        [$profileReaderId, $profileReader] = $this->person([Permission::SystemAuditEntryView]);
        $this->permissions->see($profileReaderId, $personId, VisibilityClass::Profile);
        [$signInReaderId, $signInReader] = $this->person([Permission::SystemAuditEntryView]);
        $this->permissions->see($signInReaderId, $personId, VisibilityClass::Profile, VisibilityClass::Private);
        $signInValues = function (array $as) use ($person): array {
            $values = [];
            /** @var list<array{record: array{type: string}, changes: list<array{field: string, after: mixed}>}> $items */
            $items = (array) $this->callOperation('GET', '/api/v1/auditEntries?recordType=contactPoint&limit=200&aboutPersonId='.$person->public_id, headers: $as)->assertStatus(200)->json('items');
            foreach ($items as $entry) {
                foreach ($entry['changes'] as $change) {
                    if ($change['field'] === 'value' && $entry['record']['type'] === 'contactPoint') {
                        $values[] = $change['after'];
                    }
                }
            }

            return $values;
        };

        $byProfile = $signInValues($profileReader);
        $bySignIn = $signInValues($signInReader);

        $this->assertContains(null, $byProfile, 'The sign-in address is not read by who sees the profile alone.');
        $this->assertNotContains(null, $bySignIn);
        $this->assertCount(1, array_filter($bySignIn, static fn (mixed $value): bool => is_string($value) && str_starts_with($value, 'signin-')));
    }

    public function test_entries_are_found_by_time_with_z_or_an_offset(): void
    {
        $setting = $this->declareSetting(SettingType::Integer, 0);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit, Permission::SystemAuditEntryView]);
        $this->permissions->authorizeSetting($adminId, $setting->name);
        $now = CarbonImmutable::now()->startOfSecond();
        foreach ([-10 => 1, 0 => 2, 10 => 3] as $minutes => $value) {
            $this->travelTo($now->addMinutes($minutes));
            $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => $value], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);
        }
        $this->travelTo($now->addMinutes(11));
        $recordId = (string) DB::table('settings')->where('name', $setting->name)->value('public_id');
        $base = '/api/v1/auditEntries?recordType=setting&recordId='.$recordId;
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

    public function test_a_preset_lists_the_entries_its_two_moments_list(): void
    {
        $setting = $this->declareSetting(SettingType::Integer, 0);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit, Permission::SystemAuditEntryView]);
        $this->permissions->authorizeSetting($adminId, $setting->name);
        $now = CarbonImmutable::now()->startOfSecond();
        foreach ([-2 => 1, 0 => 2] as $days => $value) {
            $this->travelTo($now->addDays($days));
            $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => $value], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);
        }
        $recordId = (string) DB::table('settings')->where('name', $setting->name)->value('public_id');
        $base = '/api/v1/auditEntries?recordType=setting&recordId='.$recordId;
        $bounds = $this->app->make(OrganizationDays::class)->moments('from', 'to', 0, 0);
        $values = fn (string $query): array => array_map(static fn (array $entry): string => (string) self::change($entry, 'value')['after'], (array) $this->callOperation('GET', $base.'&'.$query, headers: $as)->assertStatus(200)->json('items'));

        $this->assertSame(['2'], $values('datePreset=today'));
        $this->assertSame($values($bounds), $values('datePreset=today'));
        $this->assertSame(['2', '1'], $values('datePreset=last7Days'));
    }

    public function test_entries_are_narrowed_by_type_operation_request_and_integration_key(): void
    {
        $setting = $this->declareSetting(SettingType::Integer, 0);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit, Permission::SystemAuditEntryView]);
        $this->permissions->authorizeSetting($adminId, $setting->name);
        $requestIds = [];
        foreach ([1, 2, 3] as $value) {
            $requestIds[] = (string) $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => $value], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200)->headers->get('MH-Request-Id');
        }
        $recordId = (string) DB::table('settings')->where('name', $setting->name)->value('public_id');
        $base = '/api/v1/auditEntries?recordType=setting&recordId='.$recordId;
        $count = fn (string $query): int => count((array) $this->callOperation('GET', $base.$query, headers: $as)->assertStatus(200)->json('items'));

        $this->assertSame(3, $count('&type=change'));
        $this->assertSame(0, $count('&type=signIn'));
        $this->assertSame(3, $count('&operationId=setSetting'));
        $this->assertSame(0, $count('&operationId=changeSetting'));
        $this->assertSame(0, $count('&integrationKeyId='.$this->ids->next()->value));
        $byRequest = $this->callOperation('GET', $base.'&requestId='.$requestIds[1], headers: $as)->assertStatus(200);
        $this->assertSame([$requestIds[1]], array_column((array) $byRequest->json('items'), 'requestId'));
        $this->assertSame('2', self::change((array) $byRequest->json('items.0'), 'value')['after']);
    }

    public function test_entries_are_narrowed_by_where_the_work_that_acted_started(): void
    {
        AuditTestTables::ensure();
        [, $as] = $this->person([Permission::SystemAuditEntryView]);
        $actors = $this->app->make(ActorContext::class);
        $import = new Actor(ActorOrigin::Import, ActorType::System, CredentialType::None, null, cause: 'importRun:test');
        $thing = $actors->actingAs($import, static fn (): AuditedThing => DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'imported'])));
        foreach ([FakeActorContext::job(), FakeActorContext::person($this->ids->next()->value), FakeActorContext::commandLine()] as $step => $actor) {
            $actors->actingAs($actor, static fn (): bool => DB::transaction(static fn (): bool => $thing->forceFill(['name' => 'step '.$step])->save()));
        }
        $base = '/api/v1/auditEntries?recordType='.$thing->getAuditRecordType().'&recordId='.$thing->public_id;
        $actorTypes = fn (string $query): array => array_column(array_column((array) $this->callOperation('GET', $base.$query, headers: $as)->assertStatus(200)->json('items'), 'actor'), 'type');

        $this->assertSame(['commandLine', 'person', 'system', 'system'], $actorTypes(''));
        $this->assertSame(['commandLine', 'person'], $actorTypes('&actorOrigin=request,commandLine'));
        $this->assertSame(['system', 'system'], $actorTypes('&actorOrigin=job,import'));
        $this->assertSame(['system'], $actorTypes('&actorOrigin=import'));
        $this->callOperation('GET', $base.'&actorOrigin=request,someone', headers: $as)->assertStatus(400);
    }

    public function test_entries_about_a_person_are_what_they_did_and_what_was_done_for_them_and_no_one_elses(): void
    {
        AuditTestTables::ensure();
        [, $as] = $this->person([Permission::SystemAuditEntryView]);
        $aboutId = $this->ids->next()->value;
        $tag = $this->ids->next()->value;
        $write = fn (Actor $actor, string $name): AuditedThing => $this->app->make(ActorContext::class)->actingAs($actor, static fn (): AuditedThing => DB::transaction(
            static fn (): AuditedThing => Things::create(['name' => $name.' '.$tag]),
        ));
        $write(FakeActorContext::person($aboutId), 'by them');
        $write(FakeActorContext::commandLine($aboutId), 'for them');
        $write(FakeActorContext::person($this->ids->next()->value), 'by another');

        $response = $this->callOperation('GET', '/api/v1/auditEntries?aboutPersonId='.$aboutId, headers: $as);

        $names = array_map(static fn (array $entry): string => (string) self::change($entry, 'name')['after'], (array) $response->assertStatus(200)->json('items'));
        $this->assertSame(['for them '.$tag, 'by them '.$tag], $names);
        $this->callOperation('GET', '/api/v1/auditEntries?aboutPersonId=not-an-id', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['aboutPersonId']]]);
    }

    public function test_entries_by_or_about_a_merged_record_are_found_under_the_kept_persons_id(): void
    {
        AuditTestTables::ensure();
        [, $as] = $this->person([Permission::SystemAuditEntryView]);
        $actors = $this->app->make(ActorContext::class);
        $someone = FakeActorContext::person($this->ids->next()->value);
        $people = $this->app->make(PersonFixture::class);
        [$kept, $merged] = $actors->actingAs($someone, static fn (): array => [$people->person(40), $people->person(40)]);
        $tag = $this->ids->next()->value;
        $actors->actingAs(FakeActorContext::person($merged->public_id), static fn (): AuditedThing => DB::transaction(
            static fn (): AuditedThing => Things::create(['name' => 'by the merged record '.$tag]),
        ));
        $this->assertInstanceOf(Person::class, $actors->actingAs($someone, fn (): mixed => $this->app->make(PersonMerger::class)->merge($kept, $merged)));

        $byKept = (array) $this->callOperation('GET', '/api/v1/auditEntries?actorPersonId='.$kept->public_id.'&limit=200', headers: $as)->assertStatus(200)->json('items');
        $ofKept = (array) $this->callOperation('GET', '/api/v1/auditEntries?recordType=person&recordId='.$kept->public_id.'&limit=200', headers: $as)->assertStatus(200)->json('items');

        $names = array_map(static fn (array $entry): mixed => self::change($entry, 'name')['after'] ?? null, $byKept);
        $this->assertContains('by the merged record '.$tag, $names, 'What the merged record did is what the person kept did.');
        $records = array_map(static fn (array $entry): string => (string) ($entry['record']['id'] ?? ''), $ofKept);
        $this->assertContains($merged->public_id, $records, 'The merged record\'s history is the kept person\'s.');
        $this->assertContains($kept->public_id, $records);
    }

    public function test_a_database_migrations_rename_is_read_with_its_name_beside_the_entries_around_it(): void
    {
        $setting = $this->declareSetting(SettingType::Integer, 0);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit, Permission::SystemAuditEntryView]);
        $this->permissions->authorizeSetting($adminId, $setting->name);
        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 1], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);
        $migration = '9999_01_01_000000_a_sample_rename_'.strtolower($this->ids->next()->value);
        $this->app->make(MigrationWindow::class)->during(fn (): bool => $this->app->make(ActorContext::class)->actingAs(
            FakeActorContext::job('migration:'.$migration),
            fn (): bool => DB::transaction(fn (): bool => $this->app->make(AuditPath::class)->recordRename($migration, ['table.old' => ['old', 'new']])),
        ));
        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 2], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);
        $settingId = (string) DB::table('settings')->where('name', $setting->name)->value('public_id');

        $page = $this->callOperation('GET', '/api/v1/auditEntries?limit=3', headers: $as)->assertStatus(200);
        $ofMigrations = $this->callOperation('GET', '/api/v1/auditEntries?recordType=databaseMigration&limit=200', headers: $as)->assertStatus(200);

        $this->assertSame([
            ['type' => 'setting', 'id' => $settingId, 'name' => $setting->name, 'parent' => null],
            ['type' => 'databaseMigration', 'id' => null, 'name' => $migration, 'parent' => null],
            ['type' => 'setting', 'id' => $settingId, 'name' => $setting->name, 'parent' => null],
        ], ApiTestCase::withoutTags(array_column((array) $page->json('items'), 'record')));
        $this->assertSame(['after' => 'new', 'auditClass' => 'ordinary', 'before' => 'old', 'field' => 'table.old'], ApiTestCase::withoutTags(self::change((array) $page->json('items.1'), 'table.old')));
        $this->assertContains(['type' => 'databaseMigration', 'id' => null, 'name' => $migration, 'parent' => null], ApiTestCase::withoutTags(array_column((array) $ofMigrations->json('items'), 'record')));
        $this->assertSame(['databaseMigration'], array_values(array_unique(array_column(array_column((array) $ofMigrations->json('items'), 'record'), 'type'))));
    }

    public function test_an_entry_names_who_acted_and_its_record_beside_their_ids_as_they_stand_and_a_record_gone_by_its_naming_field(): void
    {
        [, $as] = $this->person([Permission::SystemAuditEntryView]);
        $actors = $this->app->make(ActorContext::class);
        $store = $this->app->make(SettingsStore::class);
        $people = $this->app->make(PersonFixture::class);
        $person = $actors->actingAs(FakeActorContext::job(), static fn (): Person => $people->person(40));
        $kept = $this->declareSetting(SettingType::Integer, 0);
        $gone = $this->declareSetting(SettingType::Integer, 0);
        $keyName = 'Key '.$this->ids->next()->value;
        $key = $actors->actingAs(FakeActorContext::person($person->public_id), fn (): IntegrationKey => DB::transaction(function () use ($store, $kept, $gone, $keyName, $person): IntegrationKey {
            $store->set($kept, 1);
            $store->set($gone, 1);

            return $this->app->make(IntegrationKeyService::class)->make($keyName, [Permission::SystemSettingEdit], null, null, $person->publicId())->key;
        }));
        $actors->actingAs(FakeActorContext::person($person->public_id), static fn (): bool|Refusal => DB::transaction(static fn (): bool|Refusal => $store->unset($gone)));
        $actors->actingAs(
            new Actor(ActorOrigin::Request, ActorType::IntegrationKey, CredentialType::IntegrationKey, $this->ids->next()->value, integrationKeyId: $key->public_id, connectionAddress: '192.0.2.50'),
            static fn (): SettingView|Refusal => DB::transaction(static fn (): SettingView|Refusal => $store->set($kept, 2)),
        );

        $byPerson = (array) $this->callOperation('GET', '/api/v1/auditEntries?actorPersonId='.$person->public_id.'&limit=200', headers: $as)->assertStatus(200)->json('items');
        $byKey = (array) $this->callOperation('GET', '/api/v1/auditEntries?integrationKeyId='.$key->public_id, headers: $as)->assertStatus(200)->json('items');

        $records = array_column($byPerson, 'record');
        $this->assertSame([['id' => $person->public_id, 'name' => $person->display_name]], array_values(array_unique(ApiTestCase::withoutTags(array_column(array_column($byPerson, 'actor'), 'person')), SORT_REGULAR)));
        $this->assertContains(['type' => 'integrationKey', 'id' => $key->public_id, 'name' => $keyName, 'parent' => null], ApiTestCase::withoutTags($records));
        $this->assertContains(['type' => 'setting', 'id' => (string) DB::table('settings')->where('name', $kept->name)->value('public_id'), 'name' => $kept->name, 'parent' => null], ApiTestCase::withoutTags($records));
        $goneNames = array_column(array_filter($records, static fn (array $record): bool => $record['type'] === 'setting' && $record['name'] !== $kept->name), 'name');
        $this->assertCount(2, $goneNames, 'The setting since removed was set, then removed.');
        $this->assertSame([$gone->name], array_values(array_unique($goneNames)), 'A record removed since is named by its naming field, as its entries hold it.');
        $this->assertSame([['id' => $key->public_id, 'name' => $keyName]], ApiTestCase::withoutTags(array_column(array_column($byKey, 'actor'), 'integrationKey')));
    }

    public function test_a_row_that_belongs_to_a_record_is_answered_with_its_parent_and_the_parents_name(): void
    {
        [, $as] = $this->person([Permission::SystemAuditEntryView]);
        $people = $this->app->make(PersonFixture::class);
        $person = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job(), static fn (): Person => $people->person(40));
        $contactPointId = (string) DB::table('contact_points')->where('person_id', $person->id)->value('public_id');

        $entries = (array) $this->callOperation('GET', '/api/v1/auditEntries?recordType=contactPoint&recordId='.$contactPointId, headers: $as)->assertStatus(200)->json('items');

        $this->assertNotSame([], $entries);
        $this->assertSame(['type' => 'contactPoint', 'id' => $contactPointId, 'name' => 'Email address for messages', 'parent' => ['type' => 'person', 'id' => $person->public_id, 'name' => $person->display_name]], ApiTestCase::withoutTags($entries[0]['record']));
    }

    public function test_a_cursor_this_list_did_not_give_and_an_undeclared_field_are_refused(): void
    {
        [, $as] = $this->person([Permission::SystemAuditEntryView]);

        $this->callOperation('GET', '/api/v1/auditEntries?cursor=notOne', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('GET', '/api/v1/auditEntries?cursor='.$this->cursorOfAnotherList(), headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('GET', '/api/v1/auditEntries?personId='.$this->ids->next()->value, headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['personId']]]);
        $this->callOperation('GET', '/api/v1/auditEntries?type=everything', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
    }

    public function test_another_persons_id_in_a_filter_finds_only_what_that_person_did(): void
    {
        [, $as] = $this->person([Permission::SystemAuditEntryView]);

        $this->callOperation('GET', '/api/v1/auditEntries?actorPersonId='.$this->ids->next()->value, headers: $as)
            ->assertStatus(200)->assertExactJson(['items' => [], 'nextCursor' => null, 'previousCursor' => null, 'recordsNotFollowed' => 0]);
    }

    /**
     * The changes of each type of record one actor made, as one caller reads them: the newest entry of
     * each type, its changes by field.
     *
     * @param  ?string  $actorId  The actor.
     * @param  array<string, string>  $as  The caller's header.
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function madeBy(?string $actorId, array $as): array
    {
        $response = $this->callOperation('GET', '/api/v1/auditEntries?actorPersonId='.$actorId, headers: $as)->assertStatus(200);
        $made = [];
        /** @var list<array{record: array{type: string}, changes: list<array{field: string}>}> $items */
        $items = (array) $response->json('items');
        foreach ($items as $entry) {
            foreach ($entry['changes'] as $change) {
                $made[$entry['record']['type']][$change['field']] ??= self::change($entry, $change['field']);
            }
        }

        return $made;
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
