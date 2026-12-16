<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Jobs\SignInPages\SendUndoAddressLink;
use App\Models\People\Person;
use App\Services\Integrations\PluginAdministration;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationSettings;
use App\Support\Refusal;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingView;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakeActorContext;

/**
 * A worker reads the settings afresh as each job begins (docs/design.md OPS-16, INT-13, INT-15, R213): an
 * admin names another transport for email and then switches the old one off, as the refusal of the
 * switch-off tells them to, and a worker that read the old name before either change still sends the next
 * link by the new one, with no restart; and a check of what depends on a transport reads the setting as
 * stored, not as the process first read it. The settings are the stored ones here, read through the one
 * reader, as a worker reads them.
 */
final class SettingsReadForEachJobTest extends NotificationsTestCase
{
    public function test_a_link_is_sent_by_the_transport_named_since_the_worker_read_its_settings_with_the_old_one_off(): void
    {
        $reader = $this->app->make(StoredSettings::class);
        $this->swap(SettingsReader::class, $reader);
        $old = $this->transport(['carriesEmail']);
        $new = $this->transport(['carriesEmail']);
        $before = $this->app->make(SettingsStore::class)->view($this->declaration());
        $this->store($old->id->value);
        // The worker starts now, and reads the settings as they stand.
        $reader->refresh();
        $this->assertSame($old->id->value, $reader->text(NotificationSettings::EMAIL_TRANSPORT), 'The worker has read its settings, naming the old transport.');
        [, $previous, $changeId] = $this->ownAddressChanged();
        $queue = 'settingsEachJob'.Str::random(12);
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch((new SendUndoAddressLink($changeId, null))->onQueue($queue)));

        $this->store($new->id->value);
        $switchedOff = $this->actors->actingAs(FakeActorContext::person(), fn (): InstalledPlugin|Refusal => DB::transaction(fn (): InstalledPlugin|Refusal => $this->app->make(PluginAdministration::class)->changeState($this->plugin($old->name()), PluginState::Off)));
        $this->assertInstanceOf(InstalledPlugin::class, $switchedOff, 'The old transport may be switched off once the setting names another.');
        $this->assertSame($old->id->value, $reader->text(NotificationSettings::EMAIL_TRANSPORT), 'Until a job begins, the worker still holds what it read.');
        [$exitCode, $output] = $this->runCommand('queue:work', ['--queue' => $queue, '--once' => true, '--sleep' => 0, '--tries' => 1]);
        $this->actors->actAs(FakeActorContext::person());
        $this->restore($before);

        $this->assertSame(0, $exitCode, $output);
        $carried = array_values(array_filter($this->outbox->carried, static fn (array $one): bool => $one['message']->to->address === $previous));
        $this->assertCount(1, $carried, 'The link reached the address the change replaced.');
        $this->assertSame($new->name(), $carried[0]['plugin'], 'By the transport the setting names now.');
        $this->assertMatchesRegularExpression('#/(?:signIn/links|sign-in/link)\?secret=[A-Za-z0-9_-]{43}#', $carried[0]['message']->text, 'The link is carried, wherever it lands.');
    }

    public function test_a_switch_off_is_refused_while_the_stored_setting_names_the_transport_though_the_process_read_it_before(): void
    {
        $reader = $this->app->make(StoredSettings::class);
        $this->swap(SettingsReader::class, $reader);
        $named = $this->transport(['carriesEmail']);
        $this->transport(['carriesEmail']);
        $before = $this->app->make(SettingsStore::class)->view($this->declaration());
        $this->restore($before);
        $reader->refresh();
        $readBefore = $reader->text(NotificationSettings::EMAIL_TRANSPORT);
        $this->store($named->id->value);

        $refused = $this->actors->actingAs(FakeActorContext::person(), fn (): InstalledPlugin|Refusal => DB::transaction(fn (): InstalledPlugin|Refusal => $this->app->make(PluginAdministration::class)->changeState($this->plugin($named->name()), PluginState::Off)));
        $this->restore($before);

        $this->assertNotSame($named->id->value, $readBefore, 'The process read the setting before it named the transport.');
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::StillDependedOn, $refused->code);
        $this->assertStringContainsString(NotificationSettings::EMAIL_TRANSPORT, $refused->message);
    }

    /**
     * The declaration of the setting that names the transport email goes by.
     */
    private function declaration(): SettingDeclaration
    {
        $declaration = $this->app->make(SettingsStore::class)->declared(NotificationSettings::EMAIL_TRANSPORT);
        $this->assertNotNull($declaration);

        return $declaration;
    }

    /**
     * Store the setting that names the transport email goes by, as an admin would.
     *
     * @param  string  $value  The transport's id.
     */
    private function store(string $value): void
    {
        $stored = $this->actors->actingAs(FakeActorContext::person(), fn (): SettingView|Refusal => DB::transaction(fn (): SettingView|Refusal => $this->app->make(SettingsStore::class)->set($this->declaration(), $value)));
        $this->assertInstanceOf(SettingView::class, $stored);
    }

    /**
     * Put the setting back as the test found it, so no later session reads a transport of this one's.
     *
     * @param  SettingView  $before  The setting as the test found it.
     */
    private function restore(SettingView $before): void
    {
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $before->isSet && is_string($before->value)
            ? $this->app->make(SettingsStore::class)->set($this->declaration(), $before->value)
            : $this->app->make(SettingsStore::class)->unset($this->declaration())));
    }

    /**
     * A person who has changed their own sign-in address, which is owed an undo link at the old one.
     *
     * @return array{0: Person, 1: string, 2: string} The person, the address replaced and the change's public id.
     */
    private function ownAddressChanged(): array
    {
        $person = $this->people->withSignIn();
        $addresses = $this->app->make(SignInAddressRepository::class);
        $previous = (string) $addresses->findForPerson($person)?->value;
        DB::transaction(fn (): mixed => $addresses->changeOwnAddress($person, 'moved-'.Str::lower(Str::random(10)).'@example.org'));
        $change = $addresses->findLatestChangeEndingSessions($person);
        $this->assertNotNull($change);

        return [$person, $previous, $change->public_id];
    }
}
