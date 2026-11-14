<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\Capabilities\Mailers;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\TextReplies;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Integrations\PaymentAbility;
use App\Support\Backups\ApplicationFolders;
use App\Support\Integrations\FoundPlugin;
use App\Support\Integrations\ManifestRefused;
use App\Support\Integrations\PluginManifest;
use Illuminate\Http\Client\Factory;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The plugin folders (docs/design.md INT-2, INT-12, SEC-25): every folder under the plugin roots that
 * holds a `manifest.json`, read once a process and again when asked, in name order.
 *
 * A folder whose manifest cannot be read is not listed, and the log says why at warning. One whose
 * manifest reads but does not fit (a capability with no contract here, another version of its contract or
 * of the webhook receiver's, a class that is missing or does not implement them or the calls of an
 * ability it declares, or a constructor that takes more than its manifest declares) is listed with the reason, so the registry can refuse it with a
 * clear message. A name found under two roots is listed once, from the first root.
 *
 * A plugin is made by the container, which would give it whatever its constructor names. So each of
 * its constructors, and those of the classes of its own namespace that they take, may take only its
 * context, a class of that namespace, a value with a default, and a core service its manifest names that
 * is on {@see SERVICES}, the fixed list of what a plugin may be given. Its settings, its secrets, other
 * plugins' stores and the database are reached through its context, or not at all (SEC-25, INT-6). No
 * service on the list offers a way to the container, and nor does what its public getters hand out: one
 * that would, such as Laravel's mail manager and the mailer it builds, is given only through a narrow
 * contract of the core's own ({@see Mailers}), and Laravel's HTTP client is given as one made with no
 * event dispatcher ({@see PluginRegistry}).
 */
final class PluginFolders
{
    /** The core services a plugin may take, beside its context, when its manifest names them. */
    public const array SERVICES = [
        ClockInterface::class,
        LoggerInterface::class,
        OutboundHttp::class,
        Factory::class,
        ApplicationFolders::class,
        DeliveryReports::class,
        Mailers::class,
        TextReplies::class,
    ];

    /**
     * The services through which a plugin reaches an outside system among those it may be given. A
     * plugin whose manifest names none of them may still reach out another way (a library that opens
     * its own connection), so naming none proves nothing: {@see runsOnDevelopment()} asks more.
     */
    public const array OUTSIDE_SERVICES = [
        OutboundHttp::class,
        Factory::class,
        Mailers::class,
    ];

    /** @var ?list<FoundPlugin> The folders, once read. */
    private ?array $found = null;

    /**
     * @param  list<string>  $roots  The folders that hold plugin folders: `server/plugins`, on a
     *                               developer's machine the development plugins' folder after it, and
     *                               in a test the test's own.
     * @param  LoggerInterface  $log  The log.
     * @param  list<string>  $developmentRoots  Those of the roots that hold the development plugins.
     */
    public function __construct(
        private readonly array $roots,
        private readonly LoggerInterface $log,
        private readonly array $developmentRoots = [],
    ) {}

    /**
     * Every plugin folder that was read.
     *
     * @return list<FoundPlugin>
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
                $text = (string) file_get_contents($file);
                try {
                    $manifest = PluginManifest::read($text, $folder);
                } catch (ManifestRefused $refused) {
                    $this->log->warning('Plugin folder not listed', ['plugin' => $folder, 'reason' => $refused->getMessage()]);

                    continue;
                }
                $byName[$folder] = new FoundPlugin($manifest, self::unfit($manifest), hash('sha256', $text), in_array($root, $this->developmentRoots, true));
            }
        }
        ksort($byName, SORT_STRING);

        return $this->found = array_values($byName);
    }

    /**
     * Forget the folders read, so the next question reads them again: a plugin placed while this
     * process runs is then found, as INT-2 asks with no restart.
     */
    public function readAgain(): void
    {
        $this->found = null;
    }

    /**
     * Whether a plugin's manifest names a way out: a service of {@see OUTSIDE_SERVICES}.
     *
     * @param  PluginManifest  $manifest  Its manifest.
     */
    public static function reachesOutside(PluginManifest $manifest): bool
    {
        return array_intersect($manifest->services, self::OUTSIDE_SERVICES) !== [];
    }

    /**
     * Whether a plugin may run on a developer's machine (OPS-6, INT-5): it is one of the development
     * plugins, or its manifest declares it local and names no way out. Any other may reach an outside
     * system by a way its manifest does not name, such as a library of its own, so it is held there.
     *
     * @param  FoundPlugin  $found  The plugin's folder as read.
     */
    public static function runsOnDevelopment(FoundPlugin $found): bool
    {
        return $found->development || ($found->manifest->local && ! self::reachesOutside($found->manifest));
    }

    /**
     * Why a manifest does not fit the contracts this server has, or null when it fits.
     *
     * @param  PluginManifest  $manifest  The manifest.
     */
    public static function unfit(PluginManifest $manifest): ?string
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
            if ($manifest->webhookResendDays === null) {
                return 'It says it receives calls, and does not say, as webhook.resendDays, the longest its sender may send a call again.';
            }
        }
        foreach ($manifest->abilities as $ability) {
            $interface = $ability instanceof PaymentAbility ? $ability->interface() : null;
            if ($interface !== null && ! is_subclass_of($manifest->class, $interface)) {
                return "It declares {$ability->value}, and its class does not implement that ability's calls.";
            }
        }
        foreach ($manifest->services as $service) {
            if (! in_array($service, self::SERVICES, true)) {
                return "Its manifest names {$service}, which is not a service a plugin may be given.";
            }
        }
        $namespace = substr($manifest->class, 0, (int) strrpos($manifest->class, '\\') + 1);

        return self::overreach($manifest->class, $namespace, $manifest->services, []);
    }

    /**
     * The classes the container builds when it makes a plugin: its class, and each class of its own
     * namespace that a constructor among them takes.
     *
     * @param  class-string  $class  The plugin's class.
     * @return list<class-string>
     */
    public static function classesOf(string $class): array
    {
        $namespace = substr($class, 0, (int) strrpos($class, '\\') + 1);
        $classes = [$class];
        for ($index = 0; $index < count($classes); $index++) {
            foreach ((new \ReflectionClass($classes[$index]))->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                $name = $type instanceof \ReflectionNamedType && ! $type->isBuiltin() ? $type->getName() : null;
                if ($name !== null && str_starts_with($name, $namespace) && class_exists($name) && ! in_array($name, $classes, true)) {
                    $classes[] = $name;
                }
            }
        }

        return $classes;
    }

    /**
     * What a class of a plugin takes beyond what it may, or null when it takes nothing more: each
     * parameter of its constructor is its context, a class of the plugin's own namespace (whose own
     * constructor is read the same way), a value with a default, or a service the manifest names.
     *
     * @param  class-string  $class  The class.
     * @param  string  $namespace  The plugin's namespace, with its last separator.
     * @param  list<string>  $services  The services its manifest names.
     * @param  list<string>  $read  The classes already read, so a class that takes itself ends.
     */
    private static function overreach(string $class, string $namespace, array $services, array $read): ?string
    {
        $constructor = (new \ReflectionClass($class))->getConstructor();
        if ($constructor === null || in_array($class, $read, true)) {
            return null;
        }
        $read[] = $class;
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (! $type instanceof \ReflectionNamedType) {
                return "{$class} takes \${$parameter->getName()} with a type the registry cannot read.";
            }
            $name = $type->getName();
            if ($type->isBuiltin()) {
                if (! $parameter->isDefaultValueAvailable()) {
                    return "{$class} takes \${$parameter->getName()}, a value with no default, which nothing gives it.";
                }

                continue;
            }
            if ($name === PluginContext::class || in_array($name, $services, true)) {
                continue;
            }
            if (str_starts_with($name, $namespace) && class_exists($name)) {
                $within = self::overreach($name, $namespace, $services, $read);
                if ($within !== null) {
                    return $within;
                }

                continue;
            }

            return "{$class} takes {$name}, which its manifest does not name among the services it takes.";
        }

        return null;
    }
}
