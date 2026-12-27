<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A press of an action of a plugin's page, as the core hands it to the plugin (INT-6): the action's key
 * and, for a form's action, a value for each field sent, each checked by its field's type first. A choice
 * is the field's own choice.
 */
final readonly class PluginActionCall
{
    /**
     * @param  string  $action  The action's key.
     * @param  array<string, string|int|float|bool|SettingChoice|null>  $values  The values by field key; none for an action of no form.
     */
    public function __construct(
        public string $action,
        #[\SensitiveParameter] public array $values = [],
    ) {}
}
