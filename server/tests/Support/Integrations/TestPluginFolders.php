<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRecords;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Tests\Support\FakeActorContext;

/**
 * Plugin folders a test makes for itself, in the run's own temp directory, each under a name of its own
 * (docs/design.md INT-2): a manifest for {@see ScriptedPlugin} by default, with whatever the test changes.
 */
final class TestPluginFolders
{
    /** Where a test plugin that reports subscriptions says a payer cancels one. */
    public const string CANCEL_URL = 'https://payments.example.org/help/cancel';

    /** The steps a test plugin that reports subscriptions gives for it. */
    public const string CANCEL_INSTRUCTIONS = 'Sign in at the payment company, open the automatic payments, choose this one and cancel it.';

    /** The folder that holds them. */
    public readonly string $root;

    /**
     * Make the folder that holds them.
     *
     * @throws \RuntimeException When it cannot be made.
     */
    public function __construct()
    {
        $this->root = sys_get_temp_dir().'/plugins-'.bin2hex(random_bytes(8));
        if (! mkdir($this->root, 0o700, true) && ! is_dir($this->root)) {
            throw new \RuntimeException('The test\'s plugin folder could not be made.');
        }
    }

    /**
     * The manifest a scripted plugin has unless the test changes it.
     *
     * @param  string  $name  The plugin's name.
     * @return array<string, mixed>
     */
    public static function scriptedManifest(string $name): array
    {
        return [
            'name' => $name,
            'version' => '1.0.0',
            'capability' => 'messageTransportInterface',
            'contractVersion' => MessageTransportInterface::VERSION,
            'class' => ScriptedPlugin::class,
            'abilities' => ['carriesEmail'],
            'settings' => [
                ['key' => 'signingSecret', 'type' => 'text', 'secret' => true, 'description' => 'The secret calls are signed with.'],
                ['key' => 'fromName', 'type' => 'text', 'secret' => false, 'description' => 'Who messages come from.'],
                ['key' => 'endpoint', 'type' => 'address', 'secret' => false, 'description' => 'Where it sends.'],
                ['key' => 'retries', 'type' => 'integer', 'secret' => false, 'description' => 'How often it tries.'],
            ],
            'leastAuthority' => 'A key that can only send.',
            'services' => [ClockInterface::class],
            'webhook' => ['contractVersion' => WebhookReceiver::RECEIVER_VERSION, 'resendDays' => 1],
            'listensTo' => [],
        ];
    }

    /**
     * Place a plugin folder with a manifest.
     *
     * @param  array<string, mixed>  $changes  What differs from the scripted manifest; a null leaves a field out.
     * @param  ?string  $raw  The manifest's text as it is, in place of a manifest made from fields.
     * @return string The plugin's name.
     */
    public function place(array $changes = [], ?string $raw = null): string
    {
        $name = 'Scripted'.bin2hex(random_bytes(6));
        mkdir($this->root.'/'.$name);
        $manifest = [...self::scriptedManifest($name), ...$changes];
        if (is_array($manifest['abilities'] ?? null) && in_array('reportsSubscriptions', $manifest['abilities'], true) && ! array_key_exists('cancelUrl', $changes) && ! array_key_exists('cancelInstructions', $changes)) {
            // A plugin that reports subscriptions says how a payer cancels one, unless the test says otherwise.
            $manifest = [...$manifest, 'cancelUrl' => self::CANCEL_URL, 'cancelInstructions' => self::CANCEL_INSTRUCTIONS];
        }
        $manifest = array_filter($manifest, static fn (mixed $value): bool => $value !== null);
        file_put_contents($this->root.'/'.$name.'/manifest.json', $raw ?? json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $name;
    }

    /**
     * Switch off each plugin record in a state the core is handed whose folder the folders a test reads
     * do not find, each saved through its audited model as an admin's change is. The run's one database
     * keeps the records every earlier test made, whose folders this test does not read, and a check of
     * every plugin in use would list each as gone; switched off, the check reads this test's plugins
     * alone, as it does on a real host.
     *
     * @param  PluginFolders  $read  The folders the test reads.
     * @param  PluginRecords  $records  The plugins' records.
     * @param  ActorContext  $actors  Who the changes are recorded as made by.
     */
    public static function switchOffTheGone(PluginFolders $read, PluginRecords $records, ActorContext $actors): void
    {
        $found = [];
        foreach ($read->found() as $folder) {
            $found[$folder->manifest->name] = true;
        }
        $actors->actingAs(FakeActorContext::person(), static function () use ($found, $records): void {
            DB::transaction(static function () use ($found, $records): void {
                foreach ($records->byName() as $name => $record) {
                    if (isset($found[$name]) || ! $record->state->isHanded()) {
                        continue;
                    }
                    $record->state = PluginState::Off;
                    $record->save();
                }
            });
        });
    }
}
