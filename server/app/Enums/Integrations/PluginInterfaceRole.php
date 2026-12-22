<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * What a published plugin interface is to a plugin (INT-19, docs/design.md section 6.2): what every plugin
 * implements, a capability's own interface, one a plugin implements beside its capability, or what the
 * core hands it.
 */
enum PluginInterfaceRole: string
{
    /** What every plugin's main class implements, whatever its capability. */
    case Common = 'common';

    /** The interface of one capability, which a plugin of that capability implements. */
    case Capability = 'capability';

    /** The receiver of calls from an outside system, which a plugin that receives calls implements beside its capability. */
    case Receiver = 'receiver';

    /** A rule inside a decision of the core, which a plugin may bring beside its capability (INT-10). */
    case Rule = 'rule';

    /** A contract the manifest's own declarations call for, which the plugin implements beside its capability: an ability's calls, or the lists a setting of type choice is picked from. */
    case Declared = 'declared';

    /** What the core hands a plugin when it makes it: its context, its settings, its store and its memory. */
    case Context = 'context';
}
