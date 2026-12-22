<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Http\Middleware\LimitRequestSize;
use App\Services\Audit\MigrationWindow;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\PublicIdGenerator;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\Secrets\Keyring;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingView;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * The stored settings and their one reader (docs/design.md OPS-16, SEC-4): the reader takes the place of
 * the declared defaults, answers what the ground and every part declare as they declared it, reads the
 * table once and keeps that snapshot, decrypts a secret, and refuses a stored value of another type.
 */
final class StoredSettingsTest extends TestCase
{
    private SettingsStore $store;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->swap(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $this->store = $this->app->make(SettingsStore::class);
    }

    public function test_the_stored_reader_is_the_one_bound_and_the_grounds_and_every_parts_declarations_read_as_declared(): void
    {
        $settings = $this->app->make(SettingsReader::class);

        $this->assertInstanceOf(StoredSettings::class, $settings);
        $this->assertSame(LimitRequestSize::DEFAULT_BYTES, $settings->integer(LimitRequestSize::SETTING));
        $this->assertSame(RateLimitSettings::DEFAULT_FRONT_ADDRESS_HEADER, $settings->text(RateLimitSettings::FRONT_ADDRESS_HEADER));
        $this->assertGreaterThan(0, $settings->integer(RateLimitSettings::perSource(RateLimitClass::SignIn)));
        $this->assertFalse($settings->has('noSuchSetting'));
        $this->expectException(\LogicException::class);
        $settings->text(LimitRequestSize::SETTING);
    }

    public function test_a_process_reads_the_table_once_and_keeps_that_snapshot_until_told_to_read_again(): void
    {
        $setting = $this->declare(SettingType::Text, 'default');
        $reader = $this->app->make(StoredSettings::class);
        $reader->refresh();
        $this->assertSame('default', $reader->text($setting->name));

        $this->set($setting, 'stored');

        $this->assertSame('default', $reader->text($setting->name));
        $reader->refresh();
        $this->assertSame('stored', $reader->text($setting->name));
    }

    public function test_a_secret_is_kept_encrypted_and_read_decrypted(): void
    {
        $setting = $this->declare(SettingType::Structured, [], true);

        $this->set($setting, ['token' => 'tok-'.$this->app->make(PublicIdGenerator::class)->next()->value]);

        $row = DB::table('settings')->where('name', $setting->name)->first();
        $this->assertNotNull($row);
        $this->assertNull($row->value);
        $this->assertStringStartsWith('{enc:', (string) $row->encrypted_value);
        $reader = $this->app->make(StoredSettings::class);
        $reader->refresh();
        $this->assertStringStartsWith('tok-', (string) $reader->structured($setting->name)['token']);
        $entry = DB::table('audit_entries')->where('record_type', 'setting')->where('record_public_id', $row->public_id)->first();
        $this->assertNotNull($entry);
        $this->assertContains(['field' => 'encryptedValue', 'auditClass' => 'secret'], ApiTestCase::withoutTags(json_decode((string) $entry->changes, true, 8, JSON_THROW_ON_ERROR)));
    }

    public function test_a_value_is_checked_against_its_type_before_it_is_stored(): void
    {
        $setting = $this->declare(SettingType::Boolean, false);

        $refused = DB::transaction(fn (): SettingView|Refusal => $this->store->set($setting, 'yes'));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(['value' => 'This setting is true or false.'], ApiTestCase::withoutTags($refused->fields));
        $this->assertSame(0, DB::table('settings')->where('name', $setting->name)->count());
    }

    public function test_with_the_table_missing_a_read_inside_a_transaction_reads_the_default_and_the_transaction_still_commits(): void
    {
        AuditTestTables::ensure();
        $setting = $this->declare(SettingType::Text, 'default');
        $tag = $this->app->make(PublicIdGenerator::class)->next()->value;
        $aside = 'settings_aside_'.strtolower($tag);
        $window = $this->app->make(MigrationWindow::class);
        $reader = $this->app->make(StoredSettings::class);
        $reader->refresh();

        $thing = DB::transaction(function () use ($window, $aside, $reader, $setting, $tag): AuditedThing {
            $window->during(static fn (): bool => DB::statement('ALTER TABLE settings RENAME TO '.$aside));
            $first = $reader->text($setting->name);
            $reader->refresh();
            $second = $reader->text($setting->name);
            $thing = Things::create(['name' => 'kept '.$tag, 'contact_email' => 'kept-'.$tag.'@example.org', 'secret_hash' => 'hash-'.$tag]);
            $window->during(static fn (): bool => DB::statement('ALTER TABLE '.$aside.' RENAME TO settings'));
            $this->assertSame(['default', 'default'], [$first, $second]);

            return $thing;
        });

        $this->assertSame(1, DB::table('audit_test_things')->where('public_id', $thing->public_id)->count());
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $thing->public_id)->count());
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('settings'));
    }

    public function test_a_stored_value_of_another_type_than_its_declaration_is_refused_not_replaced_by_the_default(): void
    {
        $asText = $this->declare(SettingType::Text, 'text');
        $this->set($asText, 'text, stored');
        $asNumber = new SettingDeclaration($asText->name, SettingType::Integer, 1);
        $declarations = new SettingDeclarations;
        $declarations->declare($asNumber, SettingGroup::SysSettings);
        $reader = new StoredSettings($declarations, $this->app->make(Keyring::class));

        $this->expectException(\LogicException::class);
        $reader->integer($asNumber->name);
    }

    /**
     * Declare a setting under a name of this test's own.
     *
     * @param  SettingType  $type  Its type.
     * @param  string|int|bool|array<array-key, mixed>  $default  Its default.
     * @param  bool  $secret  Whether it is a secret.
     */
    private function declare(SettingType $type, string|int|bool|array $default, bool $secret = false): SettingDeclaration
    {
        $declaration = new SettingDeclaration('sample'.$this->app->make(PublicIdGenerator::class)->next()->value, $type, $default, $secret);
        $this->app->make(SettingDeclarations::class)->declare($declaration, SettingGroup::SysSettings);

        return $declaration;
    }

    /**
     * Store a value through the store, in a transaction, as an operation does.
     *
     * @param  SettingDeclaration  $setting  The setting.
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     */
    private function set(SettingDeclaration $setting, string|int|bool|array $value): void
    {
        $view = DB::transaction(fn (): SettingView|Refusal => $this->store->set($setting, $value));
        $this->assertInstanceOf(SettingView::class, $view);
    }
}
