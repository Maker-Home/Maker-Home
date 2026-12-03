<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Models\Hardware\Hardware;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NotARecord;
use App\Support\Hardware\HardwareSettingValues;
use App\Support\Settings\AnyObject;
use Illuminate\Validation\Validator;

/**
 * The input of setting a piece of hardware's settings (docs/design.md HW-17): every value by its name, sent
 * whole, which replaces what it had. Each is checked against the list its type states (HW-2), and then
 * against the type's rules across settings; `after()` hands each fault to the setting it is about.
 */
#[NotARecord('settings', 'The keys are the hardware type\'s own settings, which its class declares: one named like an id field holds a value of the device and names no record here.')]
#[Describes('Its settings, by name, sent whole: they replace what it had, and a name left out takes the value it starts from. A secret is the one exception: left out, it keeps what it holds; null clears it; a text sets it. Each name is one its type states, with a value of that setting\'s type and inside its limits, or null where it may be left empty (x-catalogues.hardwareTypes, settings). A hardware setting names hardware that is on record, not retired, and of a type that holds a latch (x-catalogues.hardwareTypes, holdsLatch). A legacy reader takes no pin twice. A camera barcode reader takes a quick reply only for a camera type that has them, and the number or the words of what it is set to say.', field: 'settings', checkedBeyondRules: true)]
#[Example(['settings' => ['lockPin' => 5, 'lockOnLevel' => 'high', 'openSeconds' => 5]])]
final class SetHardwareSettingsRequest extends ApiRequest
{
    /** The field. */
    private const string SETTINGS = 'settings';

    /** What a hardware setting that names no hardware the caller may choose is refused with. */
    private const string NO_LATCH = 'Choose hardware that holds a lock.';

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
     * @param  HardwareService  $pieces  Whether the hardware a hardware setting names holds a lock.
     * @param  PermissionAnswer  $permissions  Whether the caller may see that hardware.
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    public function after(HardwareService $pieces, PermissionAnswer $permissions): array
    {
        return [
            self::SETTINGS => function (Validator $validator) use ($pieces, $permissions): void {
                $hardware = $this->route('hardwareId');
                $sent = $this->input(self::SETTINGS);
                if (! $hardware instanceof Hardware || ! is_array($sent) || $hardware->typeOf()->settings() === []) {
                    return;
                }
                foreach (HardwareSettingValues::faults($hardware->typeOf(), $sent, $hardware->settingValues(), $this->latchFault($pieces, $permissions)) as $name => $fault) {
                    $validator->errors()->add(self::SETTINGS.'.'.$name, $fault);
                }
            },
        ];
    }

    /**
     * Why the hardware an id names cannot be a hardware setting's value: one sentence alike for an id that
     * names nothing, a piece retired, a piece with no latch and a piece the caller may not see, so the refusal
     * tells nothing of hardware outside the caller's reach.
     *
     * @param  HardwareService  $pieces  Finds the hardware that holds a latch.
     * @param  PermissionAnswer  $permissions  Whether the caller may see it.
     * @return \Closure(string): ?string
     */
    private function latchFault(HardwareService $pieces, PermissionAnswer $permissions): \Closure
    {
        $caller = Caller::of($this);

        return static function (string $publicId) use ($pieces, $permissions, $caller): ?string {
            $named = $pieces->latchNamed($publicId);

            return $named !== null && $permissions->forRecord($caller, Permission::AccessHardwareView, $named) === true ? null : self::NO_LATCH;
        };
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
