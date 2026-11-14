<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\Api\CursorPager;
use App\Support\Permissions\ShellAccessSettings;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\Secrets\Keyring;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Settings\SettingView;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * The setting of who may have a shell on the server (docs/design.md PRM-8, R244): a structured setting
 * that starts empty, takes only an object keyed by person id with each value true, is changed in place
 * one person at a time so that a change never puts back what another made meanwhile, and is stored
 * through the settings' one path like any other, and is answered as an object with nobody on it as with
 * anyone. A list stored before is turned into the object by its migration.
 */
final class ShellAccessSettingTest extends TestCase
{
    public function test_the_setting_starts_empty(): void
    {
        $this->assertSame([], $this->app->make(SettingsReader::class)->structured(ShellAccessSettings::PERSON_IDS));
    }

    public function test_it_is_answered_as_an_object_with_nobody_on_it(): void
    {
        $store = $this->app->make(SettingsStore::class);
        $view = $store->view($this->declaration());
        $this->assertEquals(new \stdClass, $view->value, 'With nothing stored, the value is an empty object.');
        $this->assertEquals(new \stdClass, $view->default, 'Its default is an empty object, not a list.');

        $one = $this->app->make(PublicIdGenerator::class)->next()->value;
        $this->assertInstanceOf(SettingView::class, $this->change((object) [$one => true]));
        $emptied = $this->change((object) [$one => null]);
        $this->assertInstanceOf(SettingView::class, $emptied);
        $this->assertEquals(new \stdClass, $emptied->value, 'The last person taken off leaves an empty object.');
        $this->assertInstanceOf(SettingView::class, $this->set([]));
        $this->assertSame('{}', DB::table('settings')->where('name', ShellAccessSettings::PERSON_IDS)->value('value'), 'Nobody on it is stored as an empty object.');
        $this->assertEquals(new \stdClass, $store->view($this->declaration())->value);
    }

    public function test_only_an_object_keyed_by_person_id_with_each_value_true_is_stored(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $one = $ids->next()->value;
        $two = $ids->next()->value;

        $this->assertInstanceOf(SettingView::class, $this->set([$one => true, $two => true]));
        $this->assertSame([$one => true, $two => true], $this->stored());
        foreach ([[$one, $two], ['not an id' => true], [$one => false], [$one => 'yes'], 'text'] as $refused) {
            $answer = $this->set($refused);
            $this->assertInstanceOf(Refusal::class, $answer, (string) json_encode($refused));
            $this->assertSame('malformed', $answer->codeText());
        }
        $this->assertSame([$one => true, $two => true], $this->stored(), 'A refused value leaves the setting as it was.');
        $this->assertInstanceOf(SettingView::class, $this->set([]));
        $this->assertSame([], $this->stored(), 'Nobody on it.');
    }

    public function test_a_change_adds_or_takes_off_one_person_and_leaves_what_another_changed(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $first = $ids->next()->value;
        $added = $ids->next()->value;
        $this->assertInstanceOf(SettingView::class, $this->set([$first => true]));

        $this->assertInstanceOf(SettingView::class, $this->change((object) [$added => true]));
        $this->assertSame([$first => true, $added => true], $this->stored(), 'One admin adds a person.');
        $this->assertInstanceOf(SettingView::class, $this->change((object) [$first => null]));
        $this->assertSame([$added => true], $this->stored(), 'Another takes one off, and the one added stays.');
        $refused = $this->change((object) [$first => false]);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame([$added => true], $this->stored());
    }

    public function test_the_migration_turns_a_stored_list_into_the_object(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $one = $ids->next()->value;
        $two = $ids->next()->value;
        $declaration = $this->declaration();
        DB::beginTransaction();
        try {
            // The store as it was before the setting had its object's check: no check of its value at all.
            $asBefore = new SettingsStore(
                $this->app->make(SettingDeclarations::class),
                new SettingChecks,
                $this->app->make(Keyring::class),
                $this->app->make(NamedLock::class),
                $this->app->make(ConnectionResolverInterface::class),
                $this->app->make(CursorPager::class),
                $this->app->make(SettingsReader::class),
            );
            $before = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): SettingView|Refusal => $asBefore->set($declaration, [$one, $two]));
            $this->assertInstanceOf(SettingView::class, $before);
            $this->assertSame([$one, $two], $this->stored(), 'A list, as stored before.');

            (require database_path('migrations/2026_11_13_011100_key_shell_access_by_person.php'))->up();

            $this->assertSame([$one => true, $two => true], $this->stored());
            $this->assertSame([$one => true, $two => true], $this->app->make(StoredSettings::class)->structured(ShellAccessSettings::PERSON_IDS));
            (require database_path('migrations/2026_11_13_011100_key_shell_access_by_person.php'))->up();
            $this->assertSame([$one => true, $two => true], $this->stored(), 'An object is left as it is.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * The setting's declaration.
     */
    private function declaration(): SettingDeclaration
    {
        $declaration = $this->app->make(SettingsStore::class)->declared(ShellAccessSettings::PERSON_IDS);
        $this->assertInstanceOf(SettingDeclaration::class, $declaration);

        return $declaration;
    }

    /**
     * The value as stored now.
     *
     * @return array<array-key, mixed>
     */
    private function stored(): array
    {
        $json = DB::table('settings')->where('name', ShellAccessSettings::PERSON_IDS)->value('value');
        $value = json_decode((string) $json, true);

        return is_array($value) ? $value : [];
    }

    /**
     * Replace the value through the settings' one path, as a person.
     *
     * @param  string|array<array-key, mixed>  $value  The value sent.
     */
    private function set(string|array $value): SettingView|Refusal
    {
        $declaration = $this->declaration();

        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): SettingView|Refusal => DB::transaction(
            fn (): SettingView|Refusal => $this->app->make(SettingsStore::class)->set($declaration, $value),
        ));
    }

    /**
     * Change the value in place through the settings' one path, as a person.
     *
     * @param  \stdClass  $patch  The people to add (true) or take off (null).
     */
    private function change(\stdClass $patch): SettingView|Refusal
    {
        $declaration = $this->declaration();

        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): SettingView|Refusal => DB::transaction(
            fn (): SettingView|Refusal => $this->app->make(SettingsStore::class)->patch($declaration, $patch),
        ));
    }
}
