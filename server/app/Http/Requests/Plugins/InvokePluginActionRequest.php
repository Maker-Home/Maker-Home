<?php

declare(strict_types=1);

namespace App\Http\Requests\Plugins;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NotARecord;
use App\Support\Integrations\PickSettingValue;
use App\Support\Integrations\PlainSettingValue;

/**
 * The input of pressing an action of a plugin's page (INT-6): the action's key and, for a form's action,
 * the values by field key, a plain value or, for a field of type choice, a pick. Which keys the form takes,
 * and of which type, is checked against the plugin's page by the operation.
 */
#[Example(['action' => 'sendInvoice', 'values' => ['invoiceId' => 'INV-1042', 'copies' => 2], 'picks' => ['account' => ['id' => 'acct-1', 'name' => 'Checking']]])]
#[NotARecord('values', 'The keys are the fields of the plugin\'s own form, which the plugin declares: one named like an id field, such as invoiceId, holds a value of the outside system and names no record here.')]
#[Describes('The key of the action, as the plugin\'s page gives it.', field: 'action')]
#[NotARecord('picks', 'The keys are the fields of the plugin\'s own form, and a pick is a thing of the outside system the plugin listed among the field\'s choices: neither names a record here.')]
#[Describes('The values of the form the action sends, by field key, each of its field\'s type: text, a number, true or false, or null for none. Left out for an action of no form. A key the form does not declare is refused.', field: 'values')]
#[Describes('The values of the form\'s fields of type choice, by field key, each `{id, name}` among the field\'s choices, or null for none.', field: 'picks')]
final class InvokePluginActionRequest extends ApiRequest
{
    /**
     * The rules of the fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', 'max:40'],
            'values' => ['sometimes', 'array'],
            'values.*' => ['nullable', new PlainSettingValue],
            'picks' => ['sometimes', 'array'],
            'picks.*' => ['nullable', new PickSettingValue],
        ];
    }

    /** The action's key. */
    public function action(): string
    {
        return (string) $this->validated('action');
    }

    /**
     * The values sent, by field key, a pick among them as the object it was sent as.
     *
     * @return array<string, string|int|float|bool|array<array-key, mixed>|null>
     */
    public function values(): array
    {
        $values = [];
        $sent = $this->validated('values');
        foreach (is_array($sent) ? $sent : [] as $key => $value) {
            if (is_string($value) || is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $values[(string) $key] = $value;
            }
        }
        $picks = $this->validated('picks');
        foreach (is_array($picks) ? $picks : [] as $key => $value) {
            if (is_array($value) || $value === null) {
                $values[(string) $key] = $value;
            }
        }

        return $values;
    }

    /**
     * Whether an input key is one the rules declare; everything inside a pick is the form's to check, once
     * the plugin's page is known.
     *
     * @param  string  $inputKey  The key, in dot form.
     * @param  array<array-key, mixed>  $allowedKeys  The rules' keys.
     */
    #[\Override]
    protected function isKnownField(string $inputKey, array $allowedKeys): bool
    {
        return preg_match('/^picks\.[^.]+\./', $inputKey) === 1 || parent::isKnownField($inputKey, $allowedKeys);
    }
}
