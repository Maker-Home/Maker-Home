<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\AccessRule;
use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\Capabilities\MailerFactory;
use App\Contracts\Capabilities\MessageReplies;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginInterface;
use App\Contracts\Capabilities\TextReplies;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ImportSourceAbility;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginOwnAbility;
use App\Enums\Integrations\PluginSettingType;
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
 * plugins' stores and the database are reached through its context, or not at all (SEC-25, INT-6). The
 * taker of text replies, which can end anyone's consent to texts, is given only to a message transport
 * that declares it carries text, the one type of plugin that hears replies to texts; the handler of replies to
 * a message, which writes as the person it was sent to, only to a message transport that declares it
 * receives replies (EVT-46). No
 * service on the list offers a way to the container, and nor does what its public getters hand out: one
 * that would, such as Laravel's mail manager and the mailer it builds, is given only through a narrow
 * contract of the core's own ({@see MailerFactory}), and Laravel's HTTP client is given as one made with no
 * event dispatcher ({@see PluginRegistry}).
 */
final class PluginFolders
{
    /** Why a plugin whose class could not be loaded does not fit, for an admin; what failed is in the log alone. */
    public const string CODE_NOT_LOADED = 'Its code could not be loaded. Install the plugin again, or ask its developer for a version that works with this server.';

    /** The core services a plugin may take, beside its context, when its manifest names them. */
    public const array SERVICES = [
        ClockInterface::class,
        LoggerInterface::class,
        OutboundHttp::class,
        Factory::class,
        ApplicationFolders::class,
        DeliveryReports::class,
        MailerFactory::class,
        TextReplies::class,
        MessageReplies::class,
    ];

    /**
     * The services through which a plugin reaches an outside system among those it may be given. A
     * plugin whose manifest names none of them may still reach out another way (a library that opens
     * its own connection), so naming none proves nothing: {@see runsOnDevelopment()} asks more.
     */
    public const array EXTERNAL_SERVICES = [
        OutboundHttp::class,
        Factory::class,
        MailerFactory::class,
    ];

    /** @var ?list<FoundPlugin> The folders, once read. */
    private ?array $found = null;

    /** What the records said when the folders were last read again for them; null before any was. */
    private ?string $readFor = null;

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
                try {
                    $unfit = self::unfit($manifest);
                } catch (\Throwable $thrown) {
                    // A class of one plugin that cannot be loaded, such as one that does not parse, stops no other folder.
                    $this->log->warning('Plugin code could not be loaded', ['plugin' => $folder, 'fault' => $thrown::class, 'detail' => $thrown->getMessage()]);
                    $unfit = self::CODE_NOT_LOADED;
                }
                if ($unfit !== null) {
                    $this->log->debug('Plugin folder does not fit', ['plugin' => $folder, 'capability' => $manifest->capability?->value, 'accessRuleVersion' => $manifest->accessRuleVersion, 'reason' => $unfit]);
                }
                $byName[$folder] = new FoundPlugin($manifest, $unfit, hash('sha256', $text), in_array($root, $this->developmentRoots, true));
            }
        }
        ksort($byName, SORT_STRING);

        return $this->found = array_values($byName);
    }

    /**
     * The text of a file in a plugin's own folder, from the first root that holds the plugin, as a
     * payment plugin's checkout script is served (docs/design.md SEC-18, decision 23 of the plan); null
     * where there is no such file. The name is a bare file name, so nothing outside the folder is read.
     *
     * @param  string  $plugin  The plugin's folder name, as its manifest names it.
     * @param  string  $file  The file's name, with no folder.
     */
    public function fileText(string $plugin, string $file): ?string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,99}\z/', $file) !== 1 || str_contains($file, '..') || preg_match('/^[A-Za-z0-9_-]+\z/', $plugin) !== 1) {
            return null;
        }
        foreach ($this->roots as $root) {
            $folder = rtrim($root, '/').'/'.$plugin;
            if (! is_file($folder.'/manifest.json')) {
                continue;
            }
            $path = $folder.'/'.$file;
            $text = is_file($path) ? file_get_contents($path) : false;

            return $text === false ? null : $text;
        }

        return null;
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
     * Read the folders again for what the records say now, unless they were already read again for
     * the same: a record that disagrees with the folders sends them to be read once, and not at every
     * question after while it still disagrees, as a plugin that is missing does until an admin acts.
     *
     * @param  string  $records  What the records say, as one text that changes whenever any of them does.
     */
    public function readAgainFor(string $records): void
    {
        if ($this->readFor === $records) {
            return;
        }
        $this->readFor = $records;
        $this->found = null;
    }

    /**
     * Whether a plugin's manifest names a way out: a service of {@see EXTERNAL_SERVICES}.
     *
     * @param  PluginManifest  $manifest  Its manifest.
     */
    public static function hasExternalServices(PluginManifest $manifest): bool
    {
        return array_intersect($manifest->services, self::EXTERNAL_SERVICES) !== [];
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
        return $found->development || ($found->manifest->local && ! self::hasExternalServices($found->manifest));
    }

    /**
     * Why a manifest does not fit the contracts this server has, or null when it fits, in words an admin
     * reads: the capability's key, a name of code, is left to the log ({@see found()}). A plugin that
     * brings only an access rule names no capability, and its class is a plugin all the same. A plugin
     * fits an access rule only where it declares {@see PluginOwnAbility::AddsAccessRule} exactly when its
     * class implements {@see AccessRule}, built for the version this server takes (INT-10, INT-12).
     *
     * @param  PluginManifest  $manifest  The manifest.
     */
    public static function unfit(PluginManifest $manifest): ?string
    {
        $capability = $manifest->capability;
        $contract = $capability === null ? PluginInterface::class : $capability->contract();
        if ($contract === null) {
            return 'This version of the server cannot do the type of work this plugin is for. Update the server to a version that can, or remove the plugin.';
        }
        if ($capability !== null && $manifest->contractVersion !== $capability->contractVersion()) {
            return "It was built for another version of this server: it is of version {$manifest->contractVersion} of its type, and this server takes version {$capability->contractVersion()}. Install the version of the plugin built for this server.";
        }
        if (! class_exists($manifest->class)) {
            return 'Its code is not all there. Install the plugin again, or ask its developer for a version that works.';
        }
        if (! is_subclass_of($manifest->class, $contract)) {
            return 'Its code does not do the work it says it is for. Ask its developer for a version that works with this server.';
        }
        $unfitRule = self::unfitAccessRule($manifest);
        if ($unfitRule !== null) {
            return $unfitRule;
        }
        if ($manifest->webhookContractVersion !== null) {
            if ($manifest->webhookContractVersion !== WebhookReceiver::RECEIVER_VERSION) {
                return "It was built for another version of this server: it takes calls from its outside system the way version {$manifest->webhookContractVersion} did, and this server takes them the way version ".WebhookReceiver::RECEIVER_VERSION.' does. Install the version of the plugin built for this server.';
            }
            if (! is_subclass_of($manifest->class, WebhookReceiver::class)) {
                return 'It says its outside system sends it calls, and its code cannot take them. Ask its developer for a version that works with this server.';
            }
            if ($manifest->webhookResendDays === null) {
                return 'It says its outside system sends it calls, and does not say for how many days that system may send a call again. Ask its developer to say it.';
            }
        }
        foreach ($manifest->abilities as $ability) {
            // An ability that adds calls names the PHP interface of them, which the plugin implements.
            $interface = $ability instanceof PaymentAbility || $ability instanceof MessageTransportAbility || $ability instanceof ImportSourceAbility ? $ability->interface() : null;
            if ($interface !== null && ! is_subclass_of($manifest->class, $interface)) {
                return "It says it can do something its code cannot ({$ability->value}). Ask its developer for a version that works with this server.";
            }
        }
        foreach ($manifest->services as $service) {
            if (! in_array($service, self::SERVICES, true)) {
                return "It asks to be given a part of this server that a plugin may not have ({$service}). Ask its developer for a version that works with this server.";
            }
        }
        // A taker or handler of replies writes as whoever replied, so only a transport that hears such replies is given it.
        $takers = [
            TextReplies::class => [MessageTransportAbility::CarriesText, 'Its manifest names the taker of text replies, which only a message transport that carries text is given.'],
            MessageReplies::class => [MessageTransportAbility::ReceivesReplies, 'Its manifest names the handler of replies to messages, which only a message transport that receives replies is given.'],
        ];
        foreach ($takers as $service => [$ability, $words]) {
            if (in_array($service, $manifest->services, true) && ($capability !== Capability::MessageTransportInterface || ! in_array($ability, $manifest->abilities, true))) {
                return $words;
            }
        }
        if ($manifest->devModeSetting !== null && $manifest->setting($manifest->devModeSetting)?->type !== PluginSettingType::Boolean) {
            return 'It says it has a dev mode, and the setting it names for it is not one of its own yes-or-no settings. Ask its developer for a version that works with this server.';
        }
        // A plugin that brings only an access rule reads and never writes (INT-10).
        if ($manifest->devModeReadsOnly && ! ($capability?->onlyReads() ?? true)) {
            return 'It says its dev mode only reads, and the type of work it does can change things at its outside system. Ask its developer for a version that works with this server.';
        }
        $namespace = substr($manifest->class, 0, (int) strrpos($manifest->class, '\\') + 1);

        return self::overreach($manifest->class, $namespace, $manifest->services, []);
    }

    /**
     * Why a plugin does not fit the access rule contract, or null when it fits it or brings no rule: it
     * declares a rule its class does not implement, its class implements one it does not declare, or it
     * was built for another version of the contract. The words say "its contract", and the contract's key
     * is left to the log.
     *
     * @param  PluginManifest  $manifest  The manifest, whose class exists.
     */
    private static function unfitAccessRule(PluginManifest $manifest): ?string
    {
        $declares = $manifest->declares(PluginOwnAbility::AddsAccessRule);
        $implements = is_subclass_of($manifest->class, AccessRule::class);
        if ($declares && ! $implements) {
            return 'It says it adds a check to access, and its code does not do what its contract for that asks. Ask its developer for a version that works with this server.';
        }
        if (! $declares && $implements) {
            return 'Its code adds a check to access, and its manifest does not say so, as its contract asks. Ask its developer for a version that works with this server.';
        }
        if ($declares && $manifest->accessRuleVersion !== AccessRule::RULE_VERSION) {
            return "It was built for another version of this server: its contract for a check to access is of version {$manifest->accessRuleVersion}, and this server takes version ".AccessRule::RULE_VERSION.'. Install the version of the plugin built for this server.';
        }

        return null;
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
                return "Its code asks for something this server cannot read ({$class}, \${$parameter->getName()}). Ask its developer for a version that works with this server.";
            }
            $name = $type->getName();
            if ($type->isBuiltin()) {
                if (! $parameter->isDefaultValueAvailable()) {
                    return "Its code asks for a value nothing here gives it ({$class}, \${$parameter->getName()}). Ask its developer for a version that works with this server.";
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

            return "Its code asks for a part of this server it does not say it needs ({$class}, {$name}). Ask its developer for a version that works with this server.";
        }

        return null;
    }
}
