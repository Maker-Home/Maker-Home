<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Http\Requests\ApiRequest;
use App\Services\Events\EventInstructors;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PersonCheckedByOperation;
use App\Support\InstructorPay\PayTerms;
use Illuminate\Validation\Validator;

/**
 * The input of setting how the instructors of one class are paid, in place of what its course says
 * (docs/design.md INS-3): the type and what it needs, and the shares, all sent whole in place of what the
 * class had. Shares left out are equal parts.
 */
#[PersonCheckedByOperation('shares.*.personId', 'Each share names whom the event\'s pay goes to; setting it acts on the event, not on the person, and was never asked about them.')]
#[Describes(PayArrangementFields::TYPE_WORDS, field: 'type', checkedBeyondRules: true)]
#[Describes(PayArrangementFields::AMOUNT_WORDS, field: 'amount')]
#[Describes('A count of minor units, nothing or more.', field: 'amount.amount')]
#[Describes(PayArrangementFields::CURRENCY_WORDS, field: 'amount.currency')]
#[Describes(PayArrangementFields::PER_WORDS, field: 'per')]
#[Describes(PayArrangementFields::HOURS_WORDS, field: 'hours')]
#[Describes(PayArrangementFields::PERCENT_WORDS, field: 'percent')]
#[Describes(PayArrangementFields::MATERIALS_WORDS, field: 'materialsFeeCounts')]
#[Describes('The percent of each instructor, dividing what belongs to the class as a whole: a set amount, pay by the head and a share of the fees; pay by the hour is not divided. For a class whose attendance is submitted, where this is the one set it is given, they name exactly the instructors the class kept when its attendance was submitted, each once, and a share of anyone else is refused with malformed naming shares. For any other class they name exactly the people who teach it now, each once, and a share of a person who does not teach it is refused with unknownReference. Either way they total 100, or the call is refused with malformed naming shares. Left out, each instructor has an equal part, or for the one set the parts the class kept. Once the people who teach a class not yet submitted change, equal parts are in force again.', field: 'shares', checkedBeyondRules: true)]
#[Describes('The instructor, by their id.', field: 'shares.*.personId')]
#[Describes('Their whole percent.', field: 'shares.*.percent')]
#[Example(['type' => 'feePercent', 'percent' => 40, 'materialsFeeCounts' => false, 'shares' => [['personId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'percent' => 60], ['personId' => 'Pw3nYc8KtR2mLx6VbQ9sJe', 'percent' => 40]]])]
final class SetEventPayArrangementRequest extends ApiRequest
{
    /** What a public id is. */
    private const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...PayArrangementFields::rules(),
            'shares' => ['sometimes', 'list', 'min:1', 'max:'.EventInstructors::MOST],
            'shares.*' => ['array'],
            'shares.*.personId' => ['required', 'string', self::ID_PATTERN],
            'shares.*.percent' => ['required', 'integer:strict', 'min:0', 'max:100'],
        ];
    }

    /**
     * The checks the rules cannot state: the type takes what it needs, and the shares total 100.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            ...PayArrangementFields::after($this),
            'shares' => function (Validator $validator): void {
                $shares = $this->input('shares');
                if (! is_array($shares) || $validator->errors()->has('shares') || $validator->errors()->has('shares.*')) {
                    return;
                }
                $total = 0;
                foreach ($shares as $share) {
                    $total += is_array($share) && is_int($share['percent'] ?? null) ? $share['percent'] : 0;
                }
                if ($total !== 100) {
                    $validator->errors()->add('shares', 'The shares total 100.');
                }
            },
        ];
    }

    /**
     * The arrangement as sent.
     */
    public function terms(): PayTerms
    {
        return PayArrangementFields::terms($this);
    }

    /**
     * The shares as sent; null where they were left out.
     *
     * @return ?list<array{personId: string, percent: int}>
     */
    public function shares(): ?array
    {
        $shares = $this->validated('shares');
        if (! is_array($shares)) {
            return null;
        }

        return array_values(array_map(static fn (mixed $share): array => ['personId' => (string) $share['personId'], 'percent' => (int) $share['percent']], $shares));
    }
}
