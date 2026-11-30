<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Http\Requests\ApiRequest;
use App\Models\Hardware\Hardware;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Hardware\HardwareSettingValues;
use App\Support\Settings\AnyObject;
use Illuminate\Validation\Validator;

/**
 * The input of setting a piece of hardware's settings (docs/design.md HW-17): every value by its name, sent
 * whole, which replaces what it had. Each is checked against the list its type states (HW-2), and then
 * against the type's rules across settings; `after()` hands each fault to the setting it is about.
 */
#[Describes('Its settings, by name, sent whole: they replace what it had, and a name left out takes the value it starts from. Each name is one its type states, with a value of that setting\'s type and inside its limits, or null where it may be left empty (x-catalogues.hardwareTypes, settings). A legacy reader takes no pin twice, and the card system\'s address only with its door id and its end.', field: 'settings', checkedBeyondRules: true)]
#[Example(['settings' => ['lockPin' => 5, 'lockOnLevel' => 'high', 'openSeconds' => 5]])]
final class SetHardwareSettingsRequest extends ApiRequest
{
    /** The field. */
    private const string SETTINGS = 'settings';

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            self::SETTINGS => ['present', new AnyObject],
        ];
    }

    /**
     * The checks of the values against the list the type of the piece the path named states. A type that
     * states none is answered as not found by the operation, so nothing is checked here for it.
     *
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    public function after(): array
    {
        return [
            self::SETTINGS => function (Validator $validator): void {
                $hardware = $this->route('hardwareId');
                $sent = $this->input(self::SETTINGS);
                if (! $hardware instanceof Hardware || ! is_array($sent) || $hardware->typeOf()->settings() === []) {
                    return;
                }
                foreach (HardwareSettingValues::faults($hardware->typeOf(), $sent) as $name => $fault) {
                    $validator->errors()->add(self::SETTINGS.'.'.$name, $fault);
                }
            },
        ];
    }

    /**
     * The values, as sent.
     *
     * @return array<array-key, mixed>
     */
    public function settings(): array
    {
        $sent = $this->validated(self::SETTINGS);

        return is_array($sent) ? $sent : [];
    }

    /**
     * A name inside the settings is the after() check's to refuse, as one the type does not state.
     *
     * @param  string  $inputKey  The dotted name of a field sent.
     * @param  list<string>  $allowedKeys  The fields the rules declare.
     */
    #[\Override]
    protected function isKnownField(string $inputKey, array $allowedKeys): bool
    {
        return str_starts_with($inputKey, self::SETTINGS.'.') || parent::isKnownField($inputKey, $allowedKeys);
    }
}
