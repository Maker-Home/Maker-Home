<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Contracts\SettingsReader;
use App\Http\Requests\ApiRequest;
use App\Support\Access\AccessSettings;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Validator;

/**
 * The input of unlocking a piece of hardware by hand (docs/design.md HW-16): for how long, in seconds, from
 * 5 seconds to the limit `doorUnlockMaxSeconds` as it stands now, which the rules cannot state. The
 * shortest is a camera barcode reader's, which opens its door for a few seconds (HW-18).
 */
#[Describes('The unlock, which replaces any unlock of this hardware that holds.')]
#[Describes('For how long, in seconds: at least 5, and at most the setting doorUnlockMaxSeconds, eight hours until it is changed.', field: 'seconds', checkedBeyondRules: true)]
#[Example(['seconds' => 3600])]
final class UnlockHardwareRequest extends ApiRequest
{
    /** The shortest unlock, in seconds. */
    public const int FEWEST_SECONDS = 5;

    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'seconds' => ['required', 'integer:strict', 'min:'.self::FEWEST_SECONDS],
        ];
    }

    /**
     * The check the rules cannot state: the limit as it stands now.
     *
     * @param  SettingsReader  $settings  The limit.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(SettingsReader $settings): array
    {
        return [
            'seconds' => function (Validator $validator) use ($settings): void {
                $seconds = $this->input('seconds');
                $limit = $settings->integer(AccessSettings::DOOR_UNLOCK_MAX_SECONDS);
                if (! $validator->errors()->has('seconds') && is_int($seconds) && $seconds > $limit) {
                    $hours = intdiv($limit, 3600);
                    $validator->errors()->add('seconds', $hours >= 1 && $limit % 3600 === 0 ? "You can unlock it for at most {$hours} hours." : "You can unlock it for at most {$limit} seconds.");
                }
            },
        ];
    }

    /**
     * For how long, in seconds, as sent and checked.
     */
    public function seconds(): int
    {
        return (int) $this->validated('seconds');
    }
}
