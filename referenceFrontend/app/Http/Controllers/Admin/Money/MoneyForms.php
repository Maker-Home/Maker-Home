<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money;

use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MoneyAmount;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * What the money screens' forms read before anything is sent (docs/design.md PAY-5, PAY-10): an amount
 * typed in whole units, turned into minor units by its digits alone, a day as a date field sends it, the
 * idempotency key the form carries, and the way back to the form, with the fields at fault marked and
 * what was typed put back, when a field cannot be sent. Nothing is sent to the API then.
 */
final readonly class MoneyForms
{
    /** What a form that sent nothing says above its fields. */
    public const string NOT_SENT = 'Nothing was sent. Correct the fields marked.';

    /** The form's hidden field that carries the currency its amounts are typed in. */
    public const string CURRENCY = 'currency';

    /**
     * @param  AdminFeedback  $feedback  Where the fault is kept for the form's page.
     */
    public function __construct(private AdminFeedback $feedback) {}

    /**
     * An amount above nothing, typed in whole units of a currency.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field it is typed in.
     * @param  string  $currency  Its ISO 4217 code.
     * @return ?int Its minor units; null where it is empty, not an amount of that currency, or nothing.
     */
    public static function amount(Request $request, string $field, string $currency): ?int
    {
        $typed = FormInput::filled($request, $field);
        $amount = $typed === null ? null : MoneyAmount::minorUnits($typed, $currency);

        return $amount === null || $amount <= 0 ? null : $amount;
    }

    /**
     * What a field that holds no amount says.
     *
     * @param  string  $currency  The currency it is typed in.
     */
    public static function amountFault(string $currency): string
    {
        $decimals = MoneyAmount::decimals($currency);

        return $decimals === 0 ? 'Enter a whole amount greater than zero.' : 'Enter an amount greater than zero, such as 25.00, with at most '.$decimals.' decimal places.';
    }

    /**
     * The currency the form's amounts are typed in, as the page that drew the form wrote it.
     *
     * @param  Request  $request  The form.
     */
    public static function currency(Request $request): string
    {
        $currency = strtoupper(FormInput::text($request, self::CURRENCY));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'USD';
    }

    /**
     * A day as a date field sends it.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field.
     * @return ?string The day, `Y-m-d`; null where it is empty or not a day.
     */
    public static function day(Request $request, string $field): ?string
    {
        $typed = FormInput::filled($request, $field);
        if ($typed === null) {
            return null;
        }
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $typed);

        return $read !== false && $read->format('Y-m-d') === $typed ? $typed : null;
    }

    /**
     * The idempotency key the form carries ({@see IdempotencyKeys}).
     *
     * @param  Request  $request  The form.
     */
    public static function key(Request $request): string
    {
        return FormInput::text($request, IdempotencyKeys::FIELD);
    }

    /**
     * The address of the list a press was made on, where the press came from it: the request's Referer,
     * whole, where it is an address of this frontend at the list's own path, so a press made on a list
     * comes back to the list as the person had it (its view, its filters, its page), and the redraw in
     * place (public/assets/parts.js) draws the page the press was made on. Only the query is taken from the
     * Referer; the place it leads is always the list's own.
     *
     * @param  Request  $request  The press.
     * @param  string  $list  The list's address, whole, as the route draws it with no query.
     * @return ?string The address; null where the press came from anywhere else.
     */
    public static function backToList(Request $request, string $list): ?string
    {
        $from = (string) $request->headers->get('referer', '');
        $parts = parse_url($from);
        if (! is_array($parts) || ! str_starts_with($from, $request->getSchemeAndHttpHost().'/') || ($parts['path'] ?? null) !== parse_url($list, PHP_URL_PATH)) {
            return null;
        }
        $query = $parts['query'] ?? '';

        return $query === '' ? $list : $list.'?'.$query;
    }

    /**
     * Back to the form, with the fields that cannot be sent marked and what was typed put back.
     *
     * @param  Request  $request  The form.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The form's page.
     * @param  array<string, string>  $fields  Each field at fault, as the operation names it, and what is wrong.
     */
    public function notSent(Request $request, string $form, string $backTo, array $fields): RedirectResponse
    {
        $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, self::NOT_SENT, $fields), $form);
        $request->flashExcept(['_token']);

        return new RedirectResponse($backTo, 303);
    }
}
