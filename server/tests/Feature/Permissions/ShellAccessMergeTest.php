<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\People\PersonMerger;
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
            $this->asSomeone(static fn (): bool => DB::transaction(static fn (): bool => $store->unset($declaration)));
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
