<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\WebhookReceiver;
use App\Support\Integrations\FoundProvider;
use App\Support\Integrations\ManifestRefused;
use App\Support\Integrations\ProviderManifest;
use Psr\Log\LoggerInterface;

/**
 * The provider folders (docs/design.md INT-2, INT-12): every folder under the provider roots that holds a
 * `manifest.json`, read once a process, in name order.
 *
 * A folder whose manifest cannot be read is not listed, and the log says why at warning. One whose
 * manifest reads but does not fit the contracts this server has (a capability with no contract here,
 * another version of its contract or of the webhook receiver's, a class that is missing or does not
 * implement them) is listed with the reason, so the registry can refuse it with a clear message. A name
 * found under two roots is listed once, from the first root.
 */
final class ProviderFolders
{
    /** @var ?list<FoundProvider> The folders, once read. */
    private ?array $found = null;

    /**
     * @param  list<string>  $roots  The folders that hold provider folders: `server/providers`, and in a
     *                               test the test's own.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private readonly array $roots,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * Every provider folder that was read.
     *
     * @return list<FoundProvider>
     */
    public function found(): array
    {
        if ($this->found !== null) {
            return $this->found;
        }
        $byName = [];
        foreach ($this->roots as $root) {
            foreach (glob(rtrim($root, '/').'/*/manifest.json') ?: [] as $file) {
                $folder = basename(dirname($file));
                if (isset($byName[$folder])) {
                    continue;
                }
                try {
                    $manifest = ProviderManifest::read((string) file_get_contents($file), $folder);
                } catch (ManifestRefused $refused) {
                    $this->log->warning('Provider folder not listed', ['provider' => $folder, 'reason' => $refused->getMessage()]);

                    continue;
                }
                $byName[$folder] = new FoundProvider($manifest, self::unfit($manifest));
            }
        }
        ksort($byName, SORT_STRING);

        return $this->found = array_values($byName);
    }

    /**
     * Why a manifest does not fit the contracts this server has, or null when it fits.
     *
     * @param  ProviderManifest  $manifest  The manifest.
     */
    public static function unfit(ProviderManifest $manifest): ?string
    {
        $capability = $manifest->capability;
        $contract = $capability->contract();
        if ($contract === null) {
            return "The capability {$capability->value} has no contract in this version of the server.";
        }
        if ($manifest->contractVersion !== $capability->contractVersion()) {
            return "It was built for version {$manifest->contractVersion} of the {$capability->value} contract, and this server has version {$capability->contractVersion()}.";
        }
        if (! class_exists($manifest->class)) {
            return 'Its class cannot be found.';
        }
        if (! is_subclass_of($manifest->class, $contract)) {
            return "Its class does not implement the {$capability->value} contract.";
        }
        if ($manifest->webhookContractVersion !== null) {
            if ($manifest->webhookContractVersion !== WebhookReceiver::RECEIVER_VERSION) {
                return "It was built for version {$manifest->webhookContractVersion} of the webhook receiver contract, and this server has version ".WebhookReceiver::RECEIVER_VERSION.'.';
            }
            if (! is_subclass_of($manifest->class, WebhookReceiver::class)) {
                return 'It says it receives calls, and its class does not implement the webhook receiver contract.';
            }
        }

        return null;
    }
}
