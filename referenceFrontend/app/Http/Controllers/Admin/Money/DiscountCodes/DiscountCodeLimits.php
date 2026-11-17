<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * A discount code's limits as its create and edit forms send them (docs/design.md PAY-17): the uses in
 * all and for each person, a whole number from 1 or empty for no limit, and its first and last day, the
 * last empty for no end. Each field that cannot be sent is named, as the operation names it, with what is
 * wrong.
 */
final readonly class DiscountCodeLimits
{
    /**
     * @param  ?int  $usesAllowed  The uses in all; null for no limit.
     * @param  ?int  $usesPerPerson  The uses for each person; null for no limit.
     * @param  ?string  $startsOn  The first day, `Y-m-d`; null where it was left empty.
     * @param  ?string  $endsOn  The last day, `Y-m-d`; null for no end.
     * @param  array<string, string>  $faults  Each field that cannot be sent, and what is wrong.
     */
    public function __construct(
        public ?int $usesAllowed,
        public ?int $usesPerPerson,
        public ?string $startsOn,
        public ?string $endsOn,
        public array $faults,
    ) {}

    /**
     * Read them from a form.
     *
     * @param  Request  $request  The form, with `usesAllowed`, `usesPerPerson`, `startsOn` and `endsOn`.
     */
    public static function from(Request $request): self
    {
        $faults = [];
        $uses = [];
        foreach (['usesAllowed', 'usesPerPerson'] as $field) {
            $typed = trim(FormInput::text($request, $field));
            $number = $typed === '' ? null : FormInput::wholeNumberOf($typed);
            if ($typed !== '' && ($number === null || $number < 1)) {
                $faults[$field] = 'Enter a whole number from 1, or leave it empty for no limit.';
            }
            $uses[$field] = $number;
        }
        $startsOn = MoneyForms::day($request, 'startsOn');
        if ($startsOn === null && trim(FormInput::text($request, 'startsOn')) !== '') {
            $faults['startsOn'] = 'Enter a day.';
        }
        $endsOn = MoneyForms::day($request, 'endsOn');
        if ($endsOn === null && trim(FormInput::text($request, 'endsOn')) !== '') {
            $faults['endsOn'] = 'Enter a day, or leave it empty for no end.';
        }

        return new self($uses['usesAllowed'], $uses['usesPerPerson'], $startsOn, $endsOn, $faults);
    }
}
