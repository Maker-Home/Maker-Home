<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Enums\Integrations\Capability;
use App\Services\Integrations\PluginFolders;
use App\Services\System\PluginInterfaces;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;
use App\Support\Integrations\PluginManifest;

/**
 * The server's plugin interfaces (INT-19), read from the code: what every plugin implements,
 * each capability's interface, the interfaces a plugin implements beside its capability, what the core hands
 * a plugin, the typed objects their methods take and answer, the fields of a plugin's manifest, the services
 * a manifest may name and what adding a plugin looks like (INT-19 calls it the specification). The set is small and
 * fixed by the code, so it is one record, read whole. It names no plugin that is installed.
 */
#[Example(['allowedServices' => ['App\\Contracts\\Plugins\\PluginClock'], 'steps' => ['Copy the fake plugin of the capability to a folder of its own.', 'Write the manifest.', 'Pass the conformance suite.']])]
final readonly class PluginInterfaceSpecification
{
    /**
     * @param  list<PluginInterface>  $interfaces  The interfaces: what every plugin implements, then each capability's in the order of the capabilities, then the receiver of calls, then the rules, then what the core hands a plugin.
     * @param  list<PluginObject>  $objects  Every typed object a method of an interface takes or answers, and every one those hold, each once, by name.
     * @param  list<PluginManifestField>  $manifestFields  The fields of a plugin's `manifest.json`, as the server reads them.
     * @param  list<string>  $allowedServices  The core services a manifest may name, which a plugin's classes may then take beside their context, each by its fully qualified class or PHP interface name (SEC-25).
     * @param  list<string>  $steps  What adding a plugin looks like, in order, one sentence each.
     */
    public function __construct(
        #[AtMost(1, Capability::class, PluginInterfaces::BESIDE)] public array $interfaces,
        #[AtMost(PluginInterfaces::MOST_OBJECTS)] public array $objects,
        #[AtMost(PluginManifest::FIELDS)] public array $manifestFields,
        #[AtMost(PluginFolders::SERVICES)] public array $allowedServices,
        #[AtMost(PluginInterfaces::STEPS)] public array $steps,
    ) {}
}
