<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Services;

use App\ApiClient\ChangeServiceRequest;
use App\ApiClient\ChangeServiceRequestTerms;
use App\ApiClient\ChangeServiceRequestTermsPrice;
use App\ApiClient\CreateServiceRequest;
use App\ApiClient\CreateServiceRequestTerms;
use App\ApiClient\CreateServiceRequestTermsPrice;
use App\ApiClient\PlanTerm;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\ServiceTakenBy;
use App\Support\Admin\MoneyAmount;
use Illuminate\Http\Request;

/**
 * A service form's fields as the service operations take them (createService, changeService): its name,
 * a price for each term it is offered on, typed in whole units of the currency and sent as the count of
 * minor units the API takes ({@see MoneyAmount}), a price left empty for a term it is not offered on,
 * who may take it, its grace typed in days and sent in seconds, whether it may be taken now, and for a
 * new one whether it hands out numbered units. A price or a number that is not one, no price at all, or
 * a choice not in the contract's list cannot be sent, so it is answered here as the API answers a
 * malformed field, on that field; everything else is the API's to judge. A change sends every field, its
 * terms whole, since a term left out is taken off.
 */
final readonly class ServiceInput
{
    /** Seconds in a day: the grace is typed in days. */
    public const int DAY = 86400;

    /** The most days a grace may be typed as: a year, as the operations allow. */
    public const int MOST_DAYS = 365;

    /** The field of a term's price, followed by the term in brackets: `price[monthly]`. */
    public const string PRICE = 'price';

    /** What a person is told of a field that cannot be sent. */
    private const string NOT_SENT = 'Some of what you entered is not right.';

    /**
     * @param  Request  $request  The form's request.
     */
    public function __construct(private Request $request) {}

    /**
     * The service to make.
     *
     * @return CreateServiceRequest|Refusal Malformed, on the field, for what cannot be sent.
     */
    public function toCreate(): CreateServiceRequest|Refusal
    {
        $read = $this->read();
        if ($read instanceof Refusal) {
            return $read;
        }
        $terms = array_map(static fn (array $term): CreateServiceRequestTerms => new CreateServiceRequestTerms($term['term'], new CreateServiceRequestTermsPrice($term['amount'], $term['currency'])), $read['terms']);

        return new CreateServiceRequest($read['name'], $terms, $this->request->boolean('numbered'), $read['takenBy'], $read['gracePeriodSeconds'], $read['offered']);
    }

    /**
     * The service's fields as they now stand.
     *
     * @return ChangeServiceRequest|Refusal Malformed, on the field, for what cannot be sent.
     */
    public function toChange(): ChangeServiceRequest|Refusal
    {
        $read = $this->read();
        if ($read instanceof Refusal) {
            return $read;
        }
        $terms = array_map(static fn (array $term): ChangeServiceRequestTerms => new ChangeServiceRequestTerms($term['term'], new ChangeServiceRequestTermsPrice($term['amount'], $term['currency'])), $read['terms']);

        return new ChangeServiceRequest($read['name'], $terms, $read['takenBy'], $read['gracePeriodSeconds'], $read['offered']);
    }

    /**
     * Every field but whether it hands out numbered units.
     *
     * @return array{name: string, terms: list<array{term: PlanTerm, amount: int, currency: string}>, takenBy: ServiceTakenBy, gracePeriodSeconds: int, offered: bool}|Refusal
     */
    private function read(): array|Refusal
    {
        $faults = [];
        $currency = strtoupper(trim($this->text('currency')));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            $faults['currency'] = 'Give the currency in three letters, such as USD.';
        }
        $terms = [];
        foreach (PlanTerm::cases() as $term) {
            $field = self::PRICE.'.'.$term->value;
            $typed = trim($this->text($field));
            if ($typed === '') {
                continue;
            }
            $amount = MoneyAmount::minorUnits($typed, $currency);
            if ($amount === null) {
                $decimals = MoneyAmount::decimals($currency);
                $faults[$field] = $decimals === 0 ? 'Enter a whole amount.' : 'Enter an amount, with at most '.$decimals.' digits after the point.';

                continue;
            }
            $terms[] = ['term' => $term, 'amount' => $amount, 'currency' => $currency];
        }
        if ($terms === [] && $faults === []) {
            $faults['terms'] = 'Give a price by the month, by the year, or both.';
        }
        $days = filter_var(trim($this->text('gracePeriodDays')), FILTER_VALIDATE_INT);
        if ($days === false || $days < 0 || $days > self::MOST_DAYS) {
            $faults['gracePeriodSeconds'] = 'Enter a whole number of days, up to '.self::MOST_DAYS.'.';
        }
        $takenBy = ServiceTakenBy::tryFrom($this->text('takenBy'));
        if ($takenBy === null) {
            $faults['takenBy'] = 'Choose who may take it.';
        }
        if ($faults !== [] || $takenBy === null || $days === false) {
            return new Refusal(new RefusalError(RefusalCode::Malformed->value, self::NOT_SENT, 'The frontend could not send a field: a price or a number it cannot read, no price, or a choice not in the list.', $faults, null, null));
        }

        return [
            'name' => $this->text('name'),
            'terms' => $terms,
            'takenBy' => $takenBy,
            'gracePeriodSeconds' => $days * self::DAY,
            'offered' => $this->request->boolean('offered'),
        ];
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
