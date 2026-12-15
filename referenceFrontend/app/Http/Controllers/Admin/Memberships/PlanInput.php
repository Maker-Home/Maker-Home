<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ChangePlanRequest;
use App\ApiClient\CreatePlanRequest;
use App\ApiClient\MoneyInput;
use App\ApiClient\Omitted;
use App\ApiClient\PlanTerm;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Support\Admin\MoneyAmount;
use Illuminate\Http\Request;

/**
 * A plan form's fields as the plan operations take them (createPlan, changePlan). The price is typed in
 * whole units of its currency, with that currency's decimals, and sent as the count of minor units the
 * API takes ({@see MoneyAmount}); the grace period is typed in days and sent in seconds. A number that is
 * not one of those, a grace period too long to count in seconds, or a term that is not one of the
 * contract's, cannot be sent at all, so it is answered here as the API answers a malformed field, on
 * that field; everything else is the API's to judge. The description is sent with its line ends as a
 * line feed; a description left blank is not sent with a new plan, and is sent as none in a change. The
 * program its first term starts after is sent as chosen, None as none, and only where its choice was drawn open.
 *
 * The change form carries, beside each field, the value the page was drawn with, under {@see DRAWN}.
 * Only a field typed otherwise is sent, so a save from a page drawn before someone else's change does not
 * put that change back, and a grace period that is not a whole number of days is sent only when its days
 * were changed. A form that carries no drawn values sends every field.
 */
final readonly class PlanInput
{
    /** Seconds in a day: the grace period is typed in days. */
    public const int DAY = 86400;

    /** The most days a grace period may be typed as, so that its seconds fit an integer: the largest integer divided by a day's seconds. */
    public const int MOST_DAYS = 106751991167300;

    /** The field under which the change form carries the values its page was drawn with. */
    public const string DRAWN = 'drawn';

    /** The field of the program the plan's first term starts after. */
    public const string FIRST_TERM_PROGRAM = 'firstTermStartsAfterProgramId';

    /** The plan's yes-or-no fields. */
    public const array FLAGS = ['needsApproval', 'publicCanBuy'];

    /** What a person is told of a field that cannot be sent. */
    private const string NOT_SENT = 'Some of what you entered is not right.';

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

        return new CreatePlanRequest(...[...$read, 'description' => $read['description'] ?? Omitted::Field]);
    }

    /**
     * The plan's fields to change: each field typed otherwise than the page was drawn with.
     *
     * @return ChangePlanRequest|Refusal|null Malformed, on the field, for a number or a term that cannot be
     *                                        sent; null when no field was changed.
     */
    public function toChange(): ChangePlanRequest|Refusal|null
    {
        $read = $this->read();
        if ($read instanceof Refusal) {
            return $read;
        }
        if (is_array($this->request->request->all()[self::DRAWN] ?? null)) {
            $read = $this->changedOnly($read);
        }
        $change = new ChangePlanRequest(...$read);

        return $change->toArray() === [] ? null : $change;
    }

    /**
     * The fields read, with each one that was typed as the page was drawn with left out.
     *
     * @param  array{name: string, price: MoneyInput, term: PlanTerm, peopleCovered: int, gracePeriodSeconds: int, needsApproval: bool, publicCanBuy: bool, description: ?string, firstTermStartsAfterProgramId: string|null|Omitted}  $read  Every field as typed.
     * @return array{name: string|Omitted, price: MoneyInput|Omitted, term: PlanTerm|Omitted, peopleCovered: int|Omitted, gracePeriodSeconds: int|Omitted, needsApproval: bool|Omitted, publicCanBuy: bool|Omitted, description: string|null|Omitted, firstTermStartsAfterProgramId: string|null|Omitted}
     */
    private function changedOnly(array $read): array
    {
        $drawn = self::DRAWN.'.';
        $fields = $read;
        $fields['name'] = $read['name'] === $this->text($drawn.'name') ? Omitted::Field : $read['name'];
        $drawnCurrency = $this->text($drawn.'price.currency');
        $samePrice = $read['price']->currency === $drawnCurrency
            && $read['price']->amount === MoneyAmount::minorUnits($this->text($drawn.'price.amount'), $drawnCurrency);
        $fields['price'] = $samePrice ? Omitted::Field : $read['price'];
        $fields['term'] = $read['term']->value === $this->text($drawn.'term') ? Omitted::Field : $read['term'];
        $fields['peopleCovered'] = (string) $read['peopleCovered'] === $this->text($drawn.'peopleCovered') ? Omitted::Field : $read['peopleCovered'];
        $fields['gracePeriodSeconds'] = trim($this->text('gracePeriodDays')) === $this->text($drawn.'gracePeriodDays') ? Omitted::Field : $read['gracePeriodSeconds'];
        foreach (self::FLAGS as $flag) {
            $fields[$flag] = $read[$flag] === ($this->text($drawn.$flag) === '1') ? Omitted::Field : $read[$flag];
        }
        $fields['description'] = $read['description'] === self::description($this->text($drawn.'description')) ? Omitted::Field : $read['description'];
        $drawnProgram = $this->text($drawn.self::FIRST_TERM_PROGRAM);
        $fields[self::FIRST_TERM_PROGRAM] = $read[self::FIRST_TERM_PROGRAM] === ($drawnProgram === '' ? null : $drawnProgram) ? Omitted::Field : $read[self::FIRST_TERM_PROGRAM];

        return $fields;
    }

    /**
     * Every field, as the operations name them.
     *
     * @return array{name: string, price: MoneyInput, term: PlanTerm, peopleCovered: int, gracePeriodSeconds: int, needsApproval: bool, publicCanBuy: bool, description: ?string, firstTermStartsAfterProgramId: string|null|Omitted}|Refusal
     */
    private function read(): array|Refusal
    {
        $faults = [];
        $currency = $this->text('price.currency');
        $amount = MoneyAmount::minorUnits($this->text('price.amount'), $currency);
        if ($amount === null) {
            $decimals = MoneyAmount::decimals($currency);
            $faults['price.amount'] = $decimals === 0 ? 'Enter a whole amount.' : 'Enter an amount, with at most '.$decimals.' decimal places.';
        }
        $peopleCovered = $this->whole('peopleCovered', $faults);
        $graceDays = $this->whole('gracePeriodDays', $faults, 'gracePeriodSeconds');
        if (abs($graceDays) > self::MOST_DAYS) {
            $faults['gracePeriodSeconds'] = 'That is too many days.';
        }
        $term = PlanTerm::tryFrom($this->text('term'));
        if ($term === null) {
            $faults['term'] = 'Choose monthly or yearly.';
        }
        if ($faults !== [] || $term === null || $amount === null) {
            return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, self::NOT_SENT, 'The frontend could not send a field: an amount or a number it cannot read, or a term not in the list.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
        }

        return [
            'name' => $this->text('name'),
            'price' => new MoneyInput($amount, $currency),
            'term' => $term,
            'peopleCovered' => $peopleCovered,
            'gracePeriodSeconds' => $graceDays * self::DAY,
            'needsApproval' => $this->request->boolean('needsApproval'),
            'publicCanBuy' => $this->request->boolean('publicCanBuy'),
            'description' => self::description($this->text('description')),
            self::FIRST_TERM_PROGRAM => $this->firstTermProgram(),
        ];
    }

    /**
     * The program the plan's first term starts after, as chosen (MEM-24): its id, null for None, and left out
     * where the choice was not drawn open, so a page that could not list the programs changes nothing of it.
     */
    private function firstTermProgram(): string|null|Omitted
    {
        if (! $this->request->has(self::FIRST_TERM_PROGRAM)) {
            return Omitted::Field;
        }
        $chosen = $this->text(self::FIRST_TERM_PROGRAM);

        return $chosen === '' ? null : $chosen;
    }

    /**
     * A description as it is sent: its line ends as a line feed, and null where it is blank.
     *
     * @param  string  $typed  What was typed.
     */
    private static function description(string $typed): ?string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $typed);

        return trim($text) === '' ? null : $text;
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
