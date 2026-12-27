<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginAction;
use App\Enums\Catalogue\Permission;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;

/**
 * One action a plugin offers on its page (INT-6): its key, which `invokePluginAction` sends, the words of
 * its button, the permission it asks and whether the caller holds it, whether the plugin offers it now and
 * why not, the words of an "are you sure" where it asks one, and the section of type form or table it opens.
 * A screen draws an action the caller may not use, or the plugin does not offer, disabled with a few words,
 * and the server refuses it the same.
 */
#[Example(['key' => 'syncNow', 'label' => 'Sync now', 'permission' => 'system.pluginSetting.edit', 'mayInvoke' => true, 'enabled' => true, 'disabledReason' => null, 'confirm' => null, 'opens' => null])]
final readonly class PluginActionEntry
{
    /**
     * @param  string  $key  Its key, unique on the page.
     * @param  string  $label  The words of its button.
     * @param  Permission  $permission  The permission it asks, beside the operation's own.
     * @param  bool  $mayInvoke  Whether the caller may press it: holds the permission to use a plugin's actions and the permission it names. Worked out as it is read.
     * @param  bool  $enabled  Whether the plugin offers it now.
     * @param  ?string  $disabledReason  Why the plugin does not offer it now, in its words; null while it does.
     * @param  ?string  $confirm  The words of an "are you sure" a screen asks first; null for none.
     * @param  ?string  $opens  The key of the section of type `form` or `table` it opens, which a screen draws in its dialog or as a page; null for an act done at once.
     */
    public function __construct(
        public string $key,
        public string $label,
        public Permission $permission,
        #[Derived] public bool $mayInvoke,
        public bool $enabled,
        public ?string $disabledReason,
        public ?string $confirm,
        public ?string $opens,
    ) {}

    /**
     * The answer for an action.
     *
     * @param  PluginAction  $action  The action.
     * @param  bool  $mayInvoke  Whether the caller may press it.
     */
    public static function of(PluginAction $action, bool $mayInvoke): self
    {
        return new self($action->key, $action->label, $action->permission, $mayInvoke, $action->enabled, $action->disabledReason, $action->confirm, $action->opens);
    }
}
