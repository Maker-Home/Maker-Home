<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Services\Settings\SettingsStore;
use App\Support\Permissions\ShellAccessSettings;
use App\Support\Refusal;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingView;
use Illuminate\Support\Facades\DB;

/**
 * A merge and the list of who may have a shell on the server (docs/design.md MEM-14, R73, R132): a
 * listed admin merged into another record leaves the list naming the person kept, and not the merged
 * id, with everyone else on it as they were; a merge of a person not on the list changes nothing on it.
 * Whether the merged person is on it is read as stored now, under the setting's lock, a list stored
 * encrypted included; and a merge that moves the mark is refused to a caller who may not change system
 * settings.
 */
final class ShellAccessMergeTest extends PermissionsTestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        // The list is one setting the whole run shares, and other tests read it as nobody on it.
        $store = $this->app->make(SettingsStore::class);
        $declaration = $store->declared(ShellAccessSettings::PERSON_IDS);
        if ($declaration !== null) {
            // Kept by key, so it is emptied in place, each person on it taken off, and never removed whole.
            $listed = $this->listed();
            if ($listed !== []) {
                $this->asSomeone(static fn (): SettingView|Refusal => DB::transaction(static fn (): SettingView|Refusal => $store->patch($declaration, (object) array_fill_keys(array_keys($listed), null))));
            }
        }
        parent::tearDown();
    }

    public function test_a_listed_admin_merged_into_another_record_is_listed_as_the_person_kept(): void
    {
        $merged = $this->admin();
        $kept = $this->person();
        $other = $this->admin();
        $this->list((object) [$merged->public_id => true, $other->public_id => true]);

        $result = $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertInstanceOf(Person::class, $result);
        $listed = $this->listed();
        $this->assertArrayNotHasKey($merged->public_id, $listed, 'The merged id names nobody now.');
        $this->assertTrue($listed[$kept->public_id] ?? null, 'The person kept still has the shell.');
        $this->assertTrue($listed[$other->public_id] ?? null, 'Everyone else stays on it.');
    }

    public function test_a_merge_of_a_person_not_on_the_list_changes_nothing_on_it(): void
    {
        $listed = $this->admin();
        $this->list((object) [$listed->public_id => true]);
        $before = DB::table('settings')->where('name', ShellAccessSettings::PERSON_IDS)->value('updated_at');
        $listedBefore = $this->listed();

        $result = $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($this->person(), $this->person()));

        $this->assertInstanceOf(Person::class, $result);
        $this->assertTrue($listedBefore[$listed->public_id] ?? null);
        $this->assertSame($listedBefore, $this->listed());
        $this->assertSame($before, DB::table('settings')->where('name', ShellAccessSettings::PERSON_IDS)->value('updated_at'));
    }

    public function test_when_both_are_listed_the_list_names_the_person_kept_once(): void
    {
        $merged = $this->admin();
        $kept = $this->admin();
        $this->list((object) [$merged->public_id => true, $kept->public_id => true]);

        $result = $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertInstanceOf(Person::class, $result);
        $this->assertSame([$kept->public_id => true], array_intersect_key($this->listed(), [$merged->public_id => true, $kept->public_id => true]));
    }

    public function test_a_list_stored_encrypted_is_read_as_stored_now_and_names_the_person_kept(): void
    {
        $merged = $this->admin();
        $kept = $this->person();
        $store = $this->app->make(SettingsStore::class);
        $declaration = $store->declared(ShellAccessSettings::PERSON_IDS);
        $this->assertInstanceOf(SettingDeclaration::class, $declaration);
        // Once encrypted the list stays so, and the other tests read it as stored text: it is rolled back.
        DB::beginTransaction();
        try {
            $this->assertInstanceOf(SettingView::class, $this->asSomeone(static fn (): SettingView|Refusal => $store->set($declaration, [$merged->public_id => true], true)));
            $this->assertNull(DB::table('settings')->where('name', ShellAccessSettings::PERSON_IDS)->value('value'), 'Stored encrypted.');

            $result = $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged));

            $this->assertInstanceOf(Person::class, $result);
            $this->assertEquals((object) [$kept->public_id => true], $store->storedValue($declaration), 'The merged id is taken off and the person kept put on, though this process never read the list as stored.');
            $this->assertNull(DB::table('settings')->where('name', ShellAccessSettings::PERSON_IDS)->value('value'), 'It stays encrypted.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_merge_of_a_listed_person_is_refused_to_a_caller_who_may_not_change_system_settings(): void
    {
        $manager = $this->person();
        $this->give($manager, $this->role(['members' => Level::Manage->value], [Permission::MembersPersonMergeWithSignIn]));
        $listed = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $kept = $this->person();
        $this->list((object) [$listed->public_id => true]);
        $uri = '/api/v1/people/'.$kept->public_id.'/mergeWithSignIn';
        $body = ['mergedPersonId' => $listed->public_id, 'keepSignInOfPersonId' => $listed->public_id];

        $refused = $this->callOperation('POST', $uri, $body, $this->withTagOf('/api/v1/people/'.$kept->public_id, $this->signedIn($manager)));

        $refused->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.setting.manage');
        $this->assertNull($this->stored(Person::class)->whereKey($listed->id)->value('merged_into_person_id'));
        $this->assertTrue($this->listed()[$listed->public_id] ?? null, 'The list is as it was.');
        $admin = $this->admin();
        $this->give($admin, $this->role(['members' => Level::Manage->value], [Permission::MembersPersonMergeWithSignIn]));
        $this->callOperation('POST', $uri, $body, $this->withTagOf('/api/v1/people/'.$kept->public_id, $this->signedIn($admin)))->assertStatus(200);
        $this->assertSame([$kept->public_id => true], array_intersect_key($this->listed(), [$listed->public_id => true, $kept->public_id => true]));
        $unlisted = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $into = $this->person();
        $this->callOperation('POST', '/api/v1/people/'.$into->public_id.'/mergeWithSignIn', ['mergedPersonId' => $unlisted->public_id, 'keepSignInOfPersonId' => $unlisted->public_id], $this->withTagOf('/api/v1/people/'.$into->public_id, $this->signedIn($manager)))
            ->assertStatus(200);
    }

    /**
     * Put people on the list, in place, as an admin does.
     *
     * @param  \stdClass  $patch  The people to add.
     */
    private function list(\stdClass $patch): void
    {
        $store = $this->app->make(SettingsStore::class);
        $declaration = $store->declared(ShellAccessSettings::PERSON_IDS);
        $this->assertInstanceOf(SettingDeclaration::class, $declaration);
        $view = $this->asSomeone(static fn (): SettingView|Refusal => DB::transaction(static fn (): SettingView|Refusal => $store->patch($declaration, $patch)));
        $this->assertInstanceOf(SettingView::class, $view);
    }

    /**
     * The list as stored now.
     *
     * @return array<array-key, mixed>
     */
    private function listed(): array
    {
        $value = json_decode((string) DB::table('settings')->where('name', ShellAccessSettings::PERSON_IDS)->value('value'), true);

        return is_array($value) ? $value : [];
    }
}
