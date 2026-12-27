<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Catalogue\Permission;

/**
 * A named act a plugin offers on its page (INT-6): its key, the words of its button, the permission of
 * the catalogue it asks, whether the plugin offers it now and why not, the words of an "are you sure" where
 * it asks one, and the section of type form or table it opens where it opens one. Every press reaches the
 * plugin through the core's one operation, which asks the permission first ({@see PluginPage::invoke()}).
 */
final readonly class PluginAction
{
    /** The most characters a button's words have. */
    public const int LABEL_MAX_LENGTH = 40;

    /**
     * @param  string  $key  Its key, unique on the page.
     * @param  string  $label  The words of its button.
     * @param  Permission  $permission  The permission it asks.
     * @param  bool  $enabled  Whether the plugin offers it now.
     * @param  ?string  $disabledReason  Why the plugin does not offer it now, in its words; null while it does.
     * @param  ?string  $confirm  The words of an "are you sure"; null for an act that asks none.
     * @param  ?string  $opens  The key of the section of type form or table it opens; null for an act done at once.
     *
     * @throws PluginNonsense When a limit is broken, or an act that is off says no reason or one that is on says one.
     */
    public function __construct(
        public string $key,
        public string $label,
        public Permission $permission = Permission::SystemPluginSettingEdit,
        public bool $enabled = true,
        public ?string $disabledReason = null,
        public ?string $confirm = null,
        public ?string $opens = null,
    ) {
        PluginPageLimits::requireKey($key, 'action');
        PluginPageLimits::requireWords($label, self::LABEL_MAX_LENGTH, 'action\'s label');
        PluginPageLimits::requireOptionalWords($disabledReason, PluginPageLimits::REASON_MAX_LENGTH, 'action\'s reason');
        PluginPageLimits::requireOptionalWords($confirm, PluginPageLimits::REASON_MAX_LENGTH, 'action\'s question');
        if ($enabled === ($disabledReason !== null)) {
            throw new PluginNonsense('An action that is off says why, and one that is on says nothing.');
        }
        if ($opens !== null) {
            PluginPageLimits::requireKey($opens, 'section an action opens');
        }
    }
}
