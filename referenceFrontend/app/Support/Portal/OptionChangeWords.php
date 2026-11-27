<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\CalendarEvent;
use App\ApiClient\PricingLevelChangeOption;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationPricingLevelChange;
use App\Support\Admin\MoneyAmount;

/**
 * The words of changing the option of a registration, its pricing level (docs/design.md EVT-44, W-134), on
 * a person's registrations, an admin's list of who is registered and an instructor's card: what each other
 * option costs or gives back, as the server answers it, why the change is not offered now, and what was done.
 * A person reads "option" where the API says pricing level.
 */
final class OptionChangeWords
{
    /** The press that opens the change. */
    public const string LABEL = 'Edit option';

    /** The title of the form. */
    public const string TITLE = 'Edit option';

    /** Why the change is not offered, where the event lets no person change it, or no moment is known. */
    public const string NOT_ALLOWED = 'This event doesn\'t allow changes.';

    /** What the page of the code to scan says above it. */
    public const string CODE_WORDS = 'The new option costs more. Ask the person to scan this code and pay on their own phone. Their option changes once it is paid.';

    /** What a sold-out option says. */
    public const string SOLD_OUT = 'Sold out';

    /** The form's field that says how a dearer option is paid. */
    public const string PAY_WITH = 'payWith';

    /** The form's group of fields that carries back, by option, the amount the page drew for the saved card ({@see AmountShown}). */
    public const string SHOWN = 'shown';

    /** A person pays with their saved card. */
    public const string SAVED = 'saved';

    /** A person pays with another card, at the checkout. */
    public const string ANOTHER = 'another';

    /** An admin charges the payer's saved card. */
    public const string CHARGE = 'charge';

    /** An admin or an instructor shows the code the person scans to pay. */
    public const string CODE = 'code';

    /** What the choice of the person's other card says. */
    public const string ANOTHER_WORDS = 'Another card';

    /** What the choice of charging the payer's saved card says. */
    public const string CHARGE_WORDS = 'Charge the payer\'s saved card';

    /** What the choice of the code says. */
    public const string CODE_CHOICE_WORDS = 'Show a code to pay on their phone';

    /** What a change says once the saved card is charged. */
    public const string CHARGED = 'Paid. The option is changed.';

    /** What a change says while the charge of the saved card is still going through. */
    public const string WAITING = 'The payment is still going through. The option changes once it is paid. You do not need to pay again.';

    /** What a change says where the saved card was not charged. */
    public const string NOT_CHARGED = 'The card was not charged, so the option did not change. Try again, or choose another way to pay.';

    /**
     * What a change to one option costs or gives back, as the server answers it.
     *
     * @param  PricingLevelChangeOption  $option  The option.
     */
    public static function money(PricingLevelChangeOption $option): string
    {
        $parts = [];
        if ($option->cost !== null && $option->cost->amount > 0) {
            $parts[] = MoneyAmount::shown($option->cost->amount, $option->cost->currency).' more, paid before it changes';
            $due = $option->amountDue;
            if ($due !== null && $due->amount < $option->cost->amount) {
                $parts[] = MoneyAmount::shown($due->amount, $due->currency).' to the card after credit';
            }
        }
        if ($option->givenBack !== null && $option->givenBack->amount > 0) {
            $parts[] = MoneyAmount::shown($option->givenBack->amount, $option->givenBack->currency).' back';
        }

        return $parts === [] ? 'Same price' : implode(', ', $parts);
    }

    /**
     * The name of an option of an event, by its id; the id itself where the event's answer does not name it.
     *
     * @param  CalendarEvent  $event  The event.
     * @param  string  $levelId  The option's id.
     */
    public static function name(CalendarEvent $event, string $levelId): string
    {
        foreach ($event->pricingLevels ?? [] as $level) {
            if ($level->id === $levelId) {
                return $level->name ?? 'Option';
            }
        }

        return 'Option';
    }

    /**
     * Why the change is not offered now, for the press drawn disabled: until when it could be changed, where
     * that moment has passed, and otherwise that the event allows no change.
     *
     * @param  Registration  $registration  The registration, as the server answers it.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function notNow(Registration $registration, \DateTimeZone $zone): string
    {
        $until = $registration->pricingLevelChangeUntil;

        return $until === null ? self::NOT_ALLOWED : 'You can\'t change this after '.$until->setTimezone($zone)->format('l, F j \a\t g:i a').'.';
    }

    /**
     * What a page says once the server changed it: the new option, what goes back to the method that paid,
     * and what was added to the payer's credit, each amount the server's.
     *
     * @param  RegistrationPricingLevelChange  $changed  The server's answer.
     */
    public static function done(RegistrationPricingLevelChange $changed): string
    {
        $level = $changed->registration->pricingLevel?->name;
        $words = [$level === null ? 'The option is changed.' : "The option is now {$level}."];
        $back = $changed->givenBack;
        if ($back !== null && $back->amount > 0) {
            $words[] = MoneyAmount::shown($back->amount, $back->currency).' is being refunded to the payment method used.';
        }
        $credit = $changed->heldAsCredit;
        if ($credit !== null && $credit->amount > 0) {
            $words[] = MoneyAmount::shown($credit->amount, $credit->currency).' was added to the credit of who paid. It shows on their Billing page.';
        }

        return implode(' ', $words);
    }
}
