<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Http\Requests\ApiRequest;
use App\Services\Agreements\SignAgainByColumn;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Validator;

/**
 * The input of publishing a new version of an agreement (docs/design.md AGR-1, AGR-3): its exact text, and
 * whether it requires everyone to sign again, by a day after today.
 */
#[Describes('The exact text of the new version, which takes effect at once and is never changed. It holds more than white space.', field: 'text', checkedBeyondRules: true)]
#[Describes('The day by which everyone who signed an earlier version must sign this one, to require everyone to sign again. From that day, in the organization\'s time zone, a signature of an earlier version no longer counts. It is after today in the organization\'s time zone, so that people have time to sign, and it is refused while the server\'s update has not finished. Null or left out where earlier signatures still count.', field: 'signAgainBy', checkedBeyondRules: true)]
#[Example(['text' => 'The new text of the waiver.'])]
final class PublishAgreementVersionRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'min:1', AgreementFields::TEXT_MAX],
            'signAgainBy' => ['sometimes', 'nullable', 'string', AgreementFields::DAY_FORMAT],
        ];
    }

    /**
     * The checks the rules cannot state: the text holds more than white space, so a blank text is never
     * published and kept for good; and a day to sign again by is after today in the organization's days,
     * so that nobody is shut out the moment the version is published, and is refused while the migration
     * that keeps it has not run, since a version is never changed and the day would be lost for good.
     *
     * @param  MembershipDays  $days  Today.
     * @param  SignAgainByColumn  $column  Whether a version keeps its day yet.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days, SignAgainByColumn $column): array
    {
        return [
            'text' => function (Validator $validator): void {
                $value = $this->input('text');
                $problem = is_string($value) ? AgreementFields::textProblem($value) : null;
                if ($problem !== null) {
                    $validator->errors()->add('text', $problem);
                }
            },
            'signAgainBy' => function (Validator $validator) use ($days, $column): void {
                $day = $this->input('signAgainBy');
                if ($validator->errors()->has('signAgainBy') || ! is_string($day)) {
                    return;
                }
                if ($day <= $days->today()) {
                    $validator->errors()->add('signAgainBy', 'Choose a day after today, so that people have time to sign.');
                } elseif (! $column->isThere()) {
                    $validator->errors()->add('signAgainBy', 'You can\'t require everyone to sign again until the update finishes.');
                }
            },
        ];
    }

    /**
     * The text.
     */
    public function text(): string
    {
        return (string) $this->validated('text');
    }

    /**
     * The day by which everyone must sign the version again, `Y-m-d`; null for none.
     */
    public function signAgainBy(): ?string
    {
        $day = $this->validated('signAgainBy');

        return is_string($day) ? $day : null;
    }
}
