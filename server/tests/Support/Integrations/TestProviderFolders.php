<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\WebhookReceiver;
use Psr\Clock\ClockInterface;

/**
 * Provider folders a test makes for itself, in the run's own temp directory, each under a name of its own
 * (docs/design.md INT-2): a manifest for {@see ScriptedProvider} by default, with whatever the test changes.
 */
final class TestProviderFolders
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
        $this->root = sys_get_temp_dir().'/providers-'.bin2hex(random_bytes(8));
        if (! mkdir($this->root, 0o700, true) && ! is_dir($this->root)) {
            throw new \RuntimeException('The test\'s provider folder could not be made.');
        }
    }

    /**
     * The manifest a scripted provider has unless the test changes it.
     *
     * @param  string  $name  The provider's name.
     * @return array<string, mixed>
     */
    public static function scriptedManifest(string $name): array
    {
        return [
            'name' => $name,
            'version' => '1.0.0',
            'capability' => 'messageTransport',
            'contractVersion' => MessageTransport::VERSION,
            'class' => ScriptedProvider::class,
            'abilities' => ['carriesEmail'],
            'settings' => [
                ['key' => 'signingSecret', 'type' => 'text', 'secret' => true, 'description' => 'The secret calls are signed with.'],
                ['key' => 'fromName', 'type' => 'text', 'secret' => false, 'description' => 'Who messages come from.'],
                ['key' => 'endpoint', 'type' => 'address', 'secret' => false, 'description' => 'Where it sends.'],
                ['key' => 'retries', 'type' => 'integer', 'secret' => false, 'description' => 'How often it tries.'],
            ],
            'leastAuthority' => 'A key that can only send.',
            'services' => [ClockInterface::class],
            'webhook' => ['contractVersion' => WebhookReceiver::RECEIVER_VERSION],
            'listensTo' => [],
        ];
    }

    /**
     * Place a provider folder with a manifest.
     *
     * @param  array<string, mixed>  $changes  What differs from the scripted manifest; a null leaves a field out.
     * @param  ?string  $raw  The manifest's text as it is, in place of a manifest made from fields.
     * @return string The provider's name.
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
