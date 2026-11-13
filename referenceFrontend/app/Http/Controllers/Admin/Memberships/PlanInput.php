<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ChangePlanRequest;
use App\ApiClient\ChangePlanRequestTerm;
use App\ApiClient\CreatePlanRequest;
use App\ApiClient\Money;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use Illuminate\Http\Request;

/**
 * A plan form's fields as the plan operations take them (createPlan, changePlan). The price is typed as
 * the count of minor units the API takes, and the grace period in days, sent in seconds. A number that
 * is not a whole number, or a term that is not one of the contract's, cannot be sent at all, so it is
 * answered here as the API answers a malformed field, on that field; everything else is the API's to
 * judge.
 */
final readonly class PlanInput
{
    /** Seconds in a day: the grace period is typed in days. */
    public const int DAY = 86400;

    /** What a person is told of a field that cannot be sent. */
    private const string NOT_SENT = 'Some of what was entered needs another look.';

    /**
     * @param  Request  $request  The form's request.
     */
    public function __construct(private Request $request) {}

    /**
     * The plan to make.
     *
     * @return CreatePlanRequest|Refusal Malformed, on the field, for a number or a term that cannot be sent.
     */
    public function toCreate(): CreatePlanRequest|Refusal
    {
        $read = $this->read();
        if ($read instanceof Refusal) {
            return $read;
        }

        return new CreatePlanRequest(...$read);
    }

    /**
     * The plan's fields to change: every field of the form, as it stands.
     *
     * @return ChangePlanRequest|Refusal Malformed, on the field, for a number or a term that cannot be sent.
     */
    public function toChange(): ChangePlanRequest|Refusal
    {
        $read = $this->read();
        if ($read instanceof Refusal) {
            return $read;
        }

        return new ChangePlanRequest(...$read);
    }

    /**
     * Every field, as the operations name them.
     *
     * @return array{name: string, price: Money, term: ChangePlanRequestTerm, peopleCovered: int, gracePeriodSeconds: int, needsApproval: bool, allowsPause: bool, publicCanBuy: bool}|Refusal
     */
    private function read(): array|Refusal
    {
        $faults = [];
        $amount = $this->whole('price.amount', $faults);
        $peopleCovered = $this->whole('peopleCovered', $faults);
        $graceDays = $this->whole('gracePeriodDays', $faults, 'gracePeriodSeconds');
        $term = ChangePlanRequestTerm::tryFrom($this->text('term'));
        if ($term === null) {
            $faults['term'] = 'Choose monthly or yearly.';
        }
        if ($faults !== [] || $term === null) {
            return new Refusal(new RefusalError(RefusalCode::Malformed->value, self::NOT_SENT, 'The frontend could not send a field: a number that is not whole, or a term not in the list.', $faults));
        }

        return [
            'name' => $this->text('name'),
            'price' => new Money($amount, $this->text('price.currency')),
            'term' => $term,
            'peopleCovered' => $peopleCovered,
            'gracePeriodSeconds' => $graceDays * self::DAY,
            'needsApproval' => $this->request->boolean('needsApproval'),
            'allowsPause' => $this->request->boolean('allowsPause'),
            'publicCanBuy' => $this->request->boolean('publicCanBuy'),
        ];
    }

    /**
     * A field typed as a whole number.
     *
     * @param  string  $field  The field, in dot notation.
     * @param  array<string, string>  $faults  The fields at fault, which a field that is not a whole number joins.
     * @param  ?string  $apiField  The operation's field it is sent as, where that is another.
     * @return int Zero where it is not a whole number.
     */
    private function whole(string $field, array &$faults, ?string $apiField = null): int
    {
        $value = filter_var($this->text($field), FILTER_VALIDATE_INT);
        if ($value === false) {
            $faults[$apiField ?? $field] = 'Enter a whole number.';

            return 0;
        }

        return $value;
    }

    /**
     * A text field as it was typed.
     *
     * @param  string  $field  The field, in dot notation.
     * @return string Empty when it was not sent or is not text.
     */
    private function text(string $field): string
    {
        $value = $this->request->input($field);

        return is_string($value) ? $value : '';
    }
}
