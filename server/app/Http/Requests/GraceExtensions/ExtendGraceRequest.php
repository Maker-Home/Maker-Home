<?php

declare(strict_types=1);

namespace App\Http\Requests\GraceExtensions;

use App\Contracts\SettingsReader;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Memberships\GraceExtensionSettings;
use App\Support\Memberships\MembershipDetails;
use Illuminate\Validation\Validator;

/**
 * The input of extending a membership's grace (docs/design.md PAY-26): the last day of grace, and why, in
 * the admin's words.
 */
#[Describes('The last day of grace, in the organization\'s time zone, from today to no more than the setting graceExtensionMostDays from today (90 by default). The membership stands in grace through it, or through the plan\'s own grace where that runs later, and lapses the day after.', field: 'until', checkedBeyondRules: true)]
#[Describes('Why the grace is extended, as the admin writes it. The member is not shown it.', field: 'reason')]
#[Example(['until' => '2030-01-31', 'reason' => 'The member is between jobs and will pay at the end of the month.'])]
final class ExtendGraceRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'until' => ['required', 'string', LedgerFields::DAY_FORMAT],
            'reason' => ['required', 'string', 'min:1', 'max:'.LedgerFields::MOST_WORDS],
        ];
    }

    /**
     * The checks the rules cannot state: the last day is today or later, and no more than the setting's
     * days from today, in the organization's time zone.
     *
     * @param  MembershipDays  $days  Today.
     * @param  SettingsReader  $settings  The most days an extension may run.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days, SettingsReader $settings): array
    {
        return [
            'until' => function (Validator $validator) use ($days, $settings): void {
                $day = $this->input('until');
                if (! $validator->errors()->isEmpty() || ! is_string($day)) {
                    return;
                }
                $today = $days->today();
                $most = $settings->integer(GraceExtensionSettings::MOST_DAYS);
                $latest = MembershipDetails::addDays($today, $most);
                if ($day < $today) {
                    $validator->errors()->add('until', 'Choose a day from today on.');
                } elseif ($day > $latest) {
                    $validator->errors()->add('until', "Choose a day no more than {$most} days from today, on or before {$latest}.");
                }
            },
        ];
    }

    /**
     * The last day of grace, `Y-m-d`.
     */
    public function until(): string
    {
        return (string) $this->validated('until');
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
