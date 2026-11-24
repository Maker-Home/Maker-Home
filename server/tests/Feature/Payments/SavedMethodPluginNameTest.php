<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\PaymentMethods;
use App\Services\Payments\PaymentsReader;
use App\Support\Api\PageRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * Who holds a saved method (docs/design.md PAY-3, PAY-32): its answer names the plugin of the payment
 * company that keeps it, `pluginName` beside `pluginId`, as the list of plugins names it, for a plugin that
 * is on, one that is off and one whose folder is gone, which answers the name its record keeps. It is given
 * to whoever is given the method, the person and an admin who may view methods, and to nobody else, and a
 * page of methods reads every plugin it names in one statement.
 */
final class SavedMethodPluginNameTest extends PaymentsTestCase
{
    public function test_a_method_at_a_plugin_that_is_on_names_it_to_the_person_and_an_admin_and_to_nobody_else(): void
    {
        $plugin = $this->fakePlugin();
        $person = $this->people->person();
        $method = $this->savedFake($person, $plugin);
        [, $own] = $this->signedInWithPersonalToken(person: $person);
        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyPaymentMethodView]);
        [, $other] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        foreach ([$own, $admin] as $caller) {
            $this->methodsOf($person, $caller)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
                ->assertJsonPath('items.0.id', $method->public_id)->assertJsonPath('items.0.pluginId', $plugin->id->value)->assertJsonPath('items.0.pluginName', $plugin->name());
        }
        $refused = $this->methodsOf($person, $other)->assertStatus(404);
        $this->assertStringNotContainsString($plugin->name(), (string) $refused->getContent());
    }

    public function test_a_method_at_a_plugin_that_is_off_still_names_it(): void
    {
        $plugin = $this->fakePlugin();
        $person = $this->people->person();
        $this->savedFake($person, $plugin);
        GivenPaymentPluginUses::remove($this->settings, $plugin);
        DB::transaction(function () use ($plugin): void {
            $record = $this->stored(PluginRecord::class)->whereKey($plugin->recordId)->sole();
            $record->state = PluginState::Off;
            $record->save();
        });
        [, $own] = $this->signedIn(person: $person);

        $this->methodsOf($person, $own)->assertStatus(200)->assertJsonPath('items.0.pluginId', $plugin->id->value)->assertJsonPath('items.0.pluginName', $plugin->name());
    }

    public function test_a_method_at_a_plugin_whose_folder_is_gone_answers_the_name_its_record_keeps(): void
    {
        $plugin = $this->fakePlugin();
        $person = $this->people->person();
        $this->savedFake($person, $plugin);
        $this->removeFolder($this->folders->root.'/'.$plugin->name());
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        foreach ([PluginRegistry::class, PaymentMethods::class, PaymentsReader::class] as $holdsRegistry) {
            $this->app->forgetInstance($holdsRegistry);
        }
        $this->assertSame([], array_filter($this->app->make(PluginRegistry::class)->installed(), static fn (mixed $installed): bool => $installed->name() === $plugin->name()));
        [, $own] = $this->signedIn(person: $person);

        $this->methodsOf($person, $own)->assertStatus(200)->assertJsonPath('items.0.pluginName', $plugin->name());
    }

    public function test_a_page_of_methods_reads_every_plugin_it_names_in_one_statement(): void
    {
        $plugins = [$this->fakePlugin(), $this->fakePlugin(), $this->fakePlugin()];
        $keys = array_map(static fn (mixed $plugin): int => (int) $plugin->recordId, $plugins);
        $person = $this->people->person();
        $this->savedFake($person, $plugins[0]);
        $methods = $this->app->make(PaymentMethods::class);

        $statements = $this->pluginStatementsOf(fn (): mixed => $methods->pluginRecords([...$keys, $keys[0]]));
        $this->assertSame(1, $statements, 'Three plugins are read in one statement.');
        $this->assertSame([$plugins[0]->name(), $plugins[1]->name(), $plugins[2]->name()], array_map(static fn (int $key): string => $methods->pluginRecords($keys)[$key]->name, $keys));
        $reader = $this->app->make(PaymentsReader::class);
        $this->assertSame(1, $this->pluginStatementsOf(static fn (): mixed => $reader->savedMethods($person, new PageRequest)), 'A page reads its plugins once.');
    }

    /**
     * Read a person's saved methods.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $headers  The caller.
     * @return TestResponse<Response>
     */
    private function methodsOf(Person $person, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/paymentMethods', headers: $headers);
    }

    /**
     * How many statements something sends to the database that read the plugins' records.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function pluginStatementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return count(array_filter($log, static fn (array $entry): bool => str_contains((string) $entry['query'], '"plugins"')));
    }

    /**
     * Remove a folder and everything in it.
     *
     * @param  string  $folder  The folder.
     */
    private function removeFolder(string $folder): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $this->assertInstanceOf(\SplFileInfo::class, $entry);
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($folder);
    }
}
