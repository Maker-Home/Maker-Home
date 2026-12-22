<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Services\Settings\SettingsStore;
use App\Support\Api\CursorPager;
use App\Support\Imports\ImportSettings;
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
 * A setting that became one kept by key with an empty list stored before (docs/design.md R291, R244):
 * the import's two maps took a list until they were kept by key, so one may be stored as `[]`. It is
 * answered as the empty object it is, so a screen offers it the change in place, and a change in place
 * stores the object. Nothing is rewritten to make it so.
 */
final class KeyedSettingStoredAsListTest extends TestCase
{
    public function test_an_import_map_stored_as_an_empty_list_is_answered_and_changed_as_an_object(): void
    {
        foreach ([ImportSettings::PLAN_MAP, ImportSettings::CHAT_TRANSPORT] as $name) {
            $store = $this->app->make(SettingsStore::class);
            $declaration = $store->declared($name);
            $this->assertInstanceOf(SettingDeclaration::class, $declaration);
            $this->assertTrue($declaration->keyed);
            DB::beginTransaction();
            try {
                $this->storeAsBefore($name, []);
                $this->assertSame('[]', DB::table('settings')->where('name', $name)->value('value'), 'A list, as stored before.');

                $view = $store->view($declaration);

                $this->assertTrue($view->isSet);
                $this->assertEquals(new \stdClass, $view->value, "{$name} stored as an empty list is answered as an empty object.");
                $patched = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): SettingView|Refusal => $store->patch($declaration, new \stdClass));
                $this->assertInstanceOf(SettingView::class, $patched);
                $this->assertSame('{}', DB::table('settings')->where('name', $name)->value('value'), 'A change in place stores the object.');
            } finally {
                DB::rollBack();
            }
        }
    }

    /**
     * Store a value as the store did before the setting was kept by key: a structured setting of the
     * same name that is not, so a list is stored as one.
     *
     * @param  string  $name  The setting.
     * @param  array<array-key, mixed>  $value  The value.
     */
    private function storeAsBefore(string $name, array $value): void
    {
        $before = new SettingDeclarations;
        $declaration = new SettingDeclaration($name, SettingType::Structured, []);
        $before->declare($declaration, SettingGroup::SysSettings);
        $asBefore = new SettingsStore(
            $before,
            new SettingChecks,
            $this->app->make(Keyring::class),
            $this->app->make(NamedLock::class),
            $this->app->make(ConnectionResolverInterface::class),
            $this->app->make(CursorPager::class),
            $this->app->make(SettingsReader::class),
        );
        $stored = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): SettingView|Refusal => $asBefore->set($declaration, $value));
        $this->assertInstanceOf(SettingView::class, $stored);
    }
}
