<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Authorizer;
use App\Contracts\Capabilities\PluginAction;
use App\Contracts\Capabilities\PluginActionCall;
use App\Contracts\Capabilities\PluginActionDone;
use App\Contracts\Capabilities\PluginActions;
use App\Contracts\Capabilities\PluginFacts;
use App\Contracts\Capabilities\PluginField;
use App\Contracts\Capabilities\PluginForm;
use App\Contracts\Capabilities\PluginTable;
use App\Contracts\Capabilities\PluginText;
use App\Contracts\Capabilities\SettingChoice;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginSettingType;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * The sections a plugin describes of its page as one caller may be shown them, and the one way a press of
 * one of its actions reaches it (INT-6, SEC-17, SEC-25, SEC-65).
 *
 * A section is shown only to a caller who holds the permission it names. Before a press reaches the
 * plugin the core finds its action on the sections the caller is shown, asks the permission the action
 * names, refuses one the plugin does not offer now, and checks each value by its field's type: a value of
 * a field the form does not declare, of another type, a needed one left out, a choice not among the
 * field's, a text too long and an address SEC-65 refuses never reach it.
 */
final readonly class PluginPages
{
    /**
     * @param  PluginRegistry  $registry  The plugin, guarded.
     * @param  Authorizer  $permissions  Which permissions the caller holds.
     * @param  SettingUrlCheck  $addresses  Whether an address may be called.
     */
    public function __construct(
        private PluginRegistry $registry,
        private Authorizer $permissions,
        private SettingUrlCheck $addresses,
    ) {}

    /**
     * The sections the plugin describes that the caller may be shown, in its order.
     *
     * @return list<PluginText|PluginTable|PluginForm|PluginActions|PluginFacts>|Refusal A refusal with code `unavailable` for a fault.
     */
    public function listShown(InstalledPlugin $plugin, Caller $caller): array|Refusal
    {
        $sections = $this->registry->listPageSections($plugin);
        if ($sections instanceof Refusal) {
            return $sections;
        }
        /** @var array<string, bool> $held */
        $held = [];

        return array_values(array_filter($sections, function (PluginText|PluginTable|PluginForm|PluginActions|PluginFacts $section) use ($caller, &$held): bool {
            return $held[$section->permission->value] ??= $this->permissions->checkOperation($caller, $section->permission) === true;
        }));
    }

    /** Whether the caller may press an action: holds the permission to use a plugin's actions and the one the action names. */
    public function canInvoke(PluginAction $action, Caller $caller): bool
    {
        return $this->permissions->checkOperation($caller, Permission::SystemPluginInvoke) === true
            && $this->permissions->checkOperation($caller, $action->permission) === true;
    }

    /**
     * Press an action of the plugin's page.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  Caller  $caller  Who presses it.
     * @param  string  $key  The action's key.
     * @param  array<string, string|int|float|bool|array<array-key, mixed>|null>  $values  The form's values, by field key, as sent.
     * @return PluginActionDone|Refusal A refusal with code `invalidArgument` for an action the caller is shown
     *                                  none of, or a value at fault, by field; `permissionMissing` naming the
     *                                  action's permission; `actionRefused` for one the plugin does not offer
     *                                  now, or refuses; `addressRefused` for an address that may not be
     *                                  called; `unavailable` for a fault.
     */
    public function invoke(InstalledPlugin $plugin, Caller $caller, string $key, #[\SensitiveParameter] array $values): PluginActionDone|Refusal
    {
        $sections = $this->listShown($plugin, $caller);
        if ($sections instanceof Refusal) {
            return $sections;
        }
        [$action, $form] = self::findAction($sections, $key);
        if ($action === null) {
            return StandardRefusals::invalidArgument(['action' => 'This plugin offers no such action.']);
        }
        $held = $this->permissions->checkOperation($caller, $action->permission);
        if ($held instanceof Refusal) {
            return $held;
        }
        if (! $action->enabled) {
            return new Refusal(RefusalCode::ActionRefused, (string) $action->disabledReason, 'The plugin offers the action disabled.');
        }
        $checked = $this->checkValues($form, $values);
        if ($checked instanceof Refusal) {
            return $checked;
        }

        return $this->registry->invoke($plugin, new PluginActionCall($action->key, $checked));
    }

    /**
     * The action of a key among the sections, with the form it sends, or nulls for none.
     *
     * @param  list<PluginText|PluginTable|PluginForm|PluginActions|PluginFacts>  $sections  The sections.
     * @return array{0: ?PluginAction, 1: ?PluginForm}
     */
    private static function findAction(array $sections, string $key): array
    {
        foreach ($sections as $section) {
            if ($section instanceof PluginForm && $section->action->key === $key) {
                return [$section->action, $section];
            }
            if ($section instanceof PluginActions) {
                foreach ($section->actions as $action) {
                    if ($action->key === $key) {
                        return [$action, null];
                    }
                }
            }
        }

        return [null, null];
    }

    /**
     * The values as the plugin is handed them, each checked by its field.
     *
     * @param  ?PluginForm  $form  The form the action sends; null for an action of no form.
     * @param  array<string, string|int|float|bool|array<array-key, mixed>|null>  $values  The values, as sent.
     * @return array<string, string|int|float|bool|SettingChoice|null>|Refusal
     */
    private function checkValues(?PluginForm $form, #[\SensitiveParameter] array $values): array|Refusal
    {
        $problems = [];
        foreach (array_keys($values) as $key) {
            if ($form?->findField((string) $key) === null) {
                $problems['values.'.$key] = $form === null ? 'This action takes no values.' : 'The form has no such field.';
            }
        }
        $typed = [];
        foreach ($form === null ? [] : $form->fields as $field) {
            [$value, $problem] = self::typed($field, $values[$field->key] ?? null);
            if ($problem !== null) {
                $problems[($field->type === PluginSettingType::Choice ? 'picks.' : 'values.').$field->key] = $problem;

                continue;
            }
            $typed[$field->key] = $value;
        }
        if ($problems !== []) {
            return StandardRefusals::invalidArgument($problems);
        }
        foreach ($form === null ? [] : $form->fields as $field) {
            $value = $typed[$field->key];
            if ($field->type === PluginSettingType::Url && is_string($value)) {
                $address = $this->addresses->check($value, $field->key);
                if ($address instanceof Refusal) {
                    return new Refusal($address->code, $address->message, $address->devMessage, ['values.'.$field->key => 'This address may not be called.']);
                }
            }
        }

        return $typed;
    }

    /**
     * A value as its field takes it, with null for no problem, or null with the problem with it.
     *
     * @param  PluginField  $field  The field.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The value, as sent.
     * @return array{0: string|int|float|bool|SettingChoice|null, 1: ?string}
     */
    private static function typed(PluginField $field, #[\SensitiveParameter] string|int|float|bool|array|null $value): array
    {
        if ($value === null || $value === '') {
            return [null, $field->needed ? 'This field is needed.' : null];
        }
        if ($field->type === PluginSettingType::Choice) {
            $id = is_array($value) ? ($value['id'] ?? null) : null;
            foreach ($field->choices as $choice) {
                if ($choice->id === $id) {
                    return [$choice, null];
                }
            }

            return [null, 'Choose one of the choices given.'];
        }
        if (is_string($value) && mb_strlen($value) > PluginField::TEXT_MAX_LENGTH) {
            return [null, 'This is longer than '.PluginField::TEXT_MAX_LENGTH.' characters.'];
        }
        if (is_array($value) || ! PluginField::fits($field->type, $value, [])) {
            return [null, "This field is of the type {$field->type->value}."];
        }

        return [$value, null];
    }
}
