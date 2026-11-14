<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\WebhookReceiver;
use Psr\Clock\ClockInterface;

/**
 * Plugin folders a test makes for itself, in the run's own temp directory, each under a name of its own
 * (docs/design.md INT-2): a manifest for {@see ScriptedPlugin} by default, with whatever the test changes.
 */
final class TestPluginFolders
{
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
        $manifest = array_filter([...self::scriptedManifest($name), ...$changes], static fn (mixed $value): bool => $value !== null);
        file_put_contents($this->root.'/'.$name.'/manifest.json', $raw ?? json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $name;
    }
}
