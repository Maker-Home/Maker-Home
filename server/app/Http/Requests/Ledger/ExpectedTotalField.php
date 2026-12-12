<?php

declare(strict_types=1);

namespace App\Http\Requests\Ledger;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Ledger\ShownTotal;
use App\Support\Memberships\Money;

/**
 * The field `expectedTotal`, declared once for every call that charges an amount the server works out at
 * that call, where a read or a preview gave the caller that amount first (docs/design.md EVT-40, PAY-16):
 * an object of `amount`, a strict count of minor units, and `currency`. It is the amount after the payer's
 * credit comes off (PAY-32), the read's `amountDue`. The call charges that amount or is refused with
 * `priceChanged` ({@see ShownTotal}), so it never charges an amount the caller was not shown.
 */
final class ExpectedTotalField
{
    /** The field. */
    public const string FIELD = 'expectedTotal';

    /** The schema the contract names the object by. */
    public const string SCHEMA = 'moneyInput';

    /** What the contract says of its amount. */
    public const string AMOUNT_WORDS = 'A count of minor units.';

    /** What the contract says of its currency. */
    public const string CURRENCY_WORDS = 'An ISO 4217 currency code.';

    /** The start of what the contract says of the field, followed by the read that gave the amount. */
    public const string WORDS_BEFORE = 'The amount the caller was shown, tax included and the payer\'s credit taken off, as ';

    /** The end of what the contract says of the field, after the read that gave the amount. */
    public const string WORDS_AFTER = ', with an amount of 0 where nothing would be charged; required, or the call is refused with invalidArgument. Where what this call would charge, less the payer\'s credit that comes off it, is not this amount to the minor unit, the call is refused with priceChanged, which carries total, that amount, and nothing is charged or written.';

    /**
     * The rules of the field.
     *
     * @param  bool  $required  Whether every call sends it; false where the operation asks it only with some other field.
     * @return array<string, list<string>>
     */
    public static function rules(bool $required): array
    {
        return [
            self::FIELD => [$required ? 'required' : 'sometimes', 'array', 'min:1'],
            self::FIELD.'.amount' => ['required_with:'.self::FIELD, 'integer:strict', 'max:'.Money::LARGEST],
            self::FIELD.'.currency' => ['required_with:'.self::FIELD, 'string', PlanFields::CURRENCY_PATTERN],
        ];
    }

    /**
     * The amount sent, as checked; null where none was sent.
     *
     * @param  ApiRequest  $request  The checked request.
     */
    public static function of(ApiRequest $request): ?Money
    {
        $sent = $request->validated(self::FIELD);

        return is_array($sent) ? LedgerFields::money($sent) : null;
    }
}
