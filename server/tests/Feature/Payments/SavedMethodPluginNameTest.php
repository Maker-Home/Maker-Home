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
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * Who holds a saved method: its answer names the plugin of the payment company that keeps it, on, off or with its
 * folder gone, to whoever is given the method (PAY-3, PAY-32).
 */
final class SavedMethodPluginNameTest extends PaymentsTestCase
{
    public function test_a_method_at_a_plugin_that_is_on_names_it_to_the_person_and_an_admin_and_to_nobody_else(): void
    {
        $plugin = $this->fakePlugin();
        $person = $this->people->person();
        $method = $this->savedFake($person, $plugin);
        [, $own] = $this->signedInWithPersonalToken(person: $person);
        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MoneyPaymentMethodView, Permission::MoneyAccountView]);
        [, $other] = $this->signedIn([Permission::MembersPersonView]);

        foreach ([$own, $admin] as $caller) {
            $this->methodsOf($person, $caller)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
                ->assertJsonPath('items.0.id', $method->public_id)->assertJsonPath('items.0.plugin.id', $plugin->id->value)->assertJsonPath('items.0.plugin.name', $plugin->name());
        }
        $refused = $this->methodsOf($person, $other)->assertStatus(403);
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

        $this->methodsOf($person, $own)->assertStatus(200)->assertJsonPath('items.0.plugin.id', $plugin->id->value)->assertJsonPath('items.0.plugin.name', $plugin->name());
    }

    public function test_a_method_at_a_plugin_whose_folder_is_gone_answers_the_name_its_record_keeps(): void
    {
        $plugin = $this->fakePlugin();
        $person = $this->people->person();
        $this->savedFake($person, $plugin);
        $this->removeFolder($this->folders->root.'/'.$plugin->name());
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        foreach ([PluginRegistry::class, PaymentMethods::class, PaymentsReader::class] as $holdsRegistry) {
            $this->app->forgetInstance($holdsRegistry);
        }
        $this->assertSame([], array_filter($this->app->make(PluginRegistry::class)->installed(), static fn (mixed $installed): bool => $installed->name() === $plugin->name()));
        [, $own] = $this->signedIn(person: $person);

        $this->methodsOf($person, $own)->assertStatus(200)->assertJsonPath('items.0.plugin.name', $plugin->name());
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
