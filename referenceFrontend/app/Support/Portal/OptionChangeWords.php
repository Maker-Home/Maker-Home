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
