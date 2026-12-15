<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Sessions\SessionFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;

/**
 * The input of correcting when an instructor started and stopped a session (docs/design.md INS-2): both
 * times as they should stand, either null for not recorded, and why.
 */
#[Describes('When they started, as it should stand; null for not recorded, where the scheduled start stands.', field: 'startedAt')]
#[Describes('When they stopped, as it should stand, after the start where both are given; null for not recorded, where the scheduled end stands.', field: 'stoppedAt', checkedBeyondRules: true)]
#[Describes('Why the times are corrected, as the audit trail keeps it.', field: 'reason')]
#[Example(['startedAt' => null, 'stoppedAt' => null, 'reason' => 'The buttons were pressed by mistake on a day the class did not meet.'])]
final class CorrectTimeEntryRequest extends ApiRequest
{
    /** The most characters of the reason. */
    public const int REASON_MAX = 500;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'startedAt' => ['present', 'nullable', 'string', SessionFields::MOMENT_FORMATS],
            'stoppedAt' => ['present', 'nullable', 'string', SessionFields::MOMENT_FORMATS],
            'reason' => ['required', 'string', 'min:1', 'max:'.self::REASON_MAX],
        ];
    }

    /**
     * The check the rules cannot state: a stop is after its start where both are given.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'stoppedAt' => function (Validator $validator): void {
                if ($validator->errors()->hasAny(['startedAt', 'stoppedAt'])) {
                    return;
                }
                $startedAt = $this->input('startedAt');
                $stoppedAt = $this->input('stoppedAt');
                $started = self::moment(is_string($startedAt) ? $startedAt : null);
                $stopped = self::moment(is_string($stoppedAt) ? $stoppedAt : null);
                if ($started !== null && $stopped !== null && $stopped <= $started) {
                    $validator->errors()->add('stoppedAt', 'The end must be after the start.');
                }
            },
        ];
    }

    /**
     * When they started, as sent; null for not recorded.
     */
    public function startedAt(): ?\DateTimeImmutable
    {
        $value = $this->validated('startedAt');

        return self::moment(is_string($value) ? $value : null);
    }

    /**
     * When they stopped, as sent; null for not recorded.
     */
    public function stoppedAt(): ?\DateTimeImmutable
    {
        $value = $this->validated('stoppedAt');

        return self::moment(is_string($value) ? $value : null);
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    /**
     * A moment sent, in UTC; null for null.
     *
     * @param  ?string  $value  What was sent.
     */
    private static function moment(?string $value): ?\DateTimeImmutable
    {
        return $value === null ? null : CarbonImmutable::parse($value)->utc()->toDateTimeImmutable();
    }
}
