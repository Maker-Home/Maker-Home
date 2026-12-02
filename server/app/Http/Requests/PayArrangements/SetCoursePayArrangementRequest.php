<?php

declare(strict_types=1);

namespace App\Http\Requests\PayArrangements;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\InstructorPay\PayTerms;
use Illuminate\Validation\Validator;

/**
 * The input of setting how the instructors of every class of a course are paid (docs/design.md INS-3):
 * the type and what it needs, sent whole, in place of what the course had.
 */
#[Describes(PayArrangementFields::TYPE_WORDS, field: 'type', checkedBeyondRules: true)]
#[Describes(PayArrangementFields::AMOUNT_WORDS, field: 'amount')]
#[Describes('A count of minor units, nothing or more.', field: 'amount.amount')]
#[Describes(PayArrangementFields::CURRENCY_WORDS, field: 'amount.currency')]
#[Describes(PayArrangementFields::PER_WORDS, field: 'per')]
#[Describes(PayArrangementFields::HOURS_WORDS, field: 'hours')]
#[Describes(PayArrangementFields::PERCENT_WORDS, field: 'percent')]
#[Describes(PayArrangementFields::MATERIALS_WORDS, field: 'materialsFeeCounts')]
#[Example(['type' => 'hourly', 'amount' => ['amount' => 2500, 'currency' => 'USD'], 'hours' => 'taught'])]
final class SetCoursePayArrangementRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return PayArrangementFields::rules();
    }

    /**
     * The check the rules cannot state.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return PayArrangementFields::after($this);
    }

    /**
     * The arrangement as sent.
     */
    public function terms(): PayTerms
    {
        return PayArrangementFields::terms($this);
    }
}
