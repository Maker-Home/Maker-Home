<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The calendar's answers as listEvents and listEventCategories give them, for the tests of the calendar's
 * pages and of its lines, in placeholder words. A test scripts each through a transport that holds it to
 * the contract. Every moment is counted from the moment a test gives.
 */
final class CalendarAnswers
{
    /** How the API writes a moment. */
    public const string MOMENT = 'Y-m-d\TH:i:s\Z';

    /**
     * One event as listEvents answers it: by default a class for everyone of one meeting, in an area, that
     * a person registers for here, with both prices and seats to spare, read by a visitor.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  \DateTimeImmutable  $starts  When its first meeting starts.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults, as the contract names them.
     * @param  int  $meetings  How many meetings, a week apart.
     * @param  string  $zone  The organization's time zone, in which each meeting's day is told.
     * @return array<string, mixed>
     */
    public static function event(string $word, string $title, \DateTimeImmutable $starts, array $fields = [], int $meetings = 1, string $zone = 'UTC'): array
    {
        $times = [];
        for ($meeting = 0; $meeting < $meetings; $meeting++) {
            $begins = $starts->modify('+'.(7 * $meeting).' days');
            $times[] = [
                'id' => A::id($word.'m'.$meeting),
                'startsAt' => $begins->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT),
                'endsAt' => $begins->modify('+2 hours')->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT),
                'day' => $begins->setTimezone(new \DateTimeZone($zone))->format('Y-m-d'),
            ];
        }

        return self::given(array_replace([
            'id' => A::id($word),
            'title' => $title,
            'description' => 'A sample description.',
            'type' => 'class',
            'course' => ['id' => A::id('course'), 'name' => 'Sample course'],
            'categories' => [self::category('category', 'Sample category')],
            'audience' => 'everyone',
            'place' => ['type' => 'area', 'area' => ['id' => A::id('area'), 'name' => 'Area one'], 'address' => null, 'words' => null],
            'meetings' => $times,
            'registration' => 'here',
            'seats' => ['limit' => 8, 'left' => 8, 'standing' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'prices' => ['member' => self::money(2000), 'nonmember' => self::money(3500), 'materialsFee' => null],
            'priceFor' => 'nonmember',
            'asks' => [],
            'ageLines' => [],
            'waiverAsked' => false,
            'whole' => true,
            'over' => false,
            'move' => null,
            'cancellation' => null,
            'terms' => ['cancelHoursBefore' => 24, 'refundPercentAfter' => 0, 'fullRefundUntil' => null, 'registrationClosesAt' => null], 'yours' => null,
        ], $fields));
    }

    /**
     * An event's answer as the server writes it: who it is for and its age lines in who can come, where a
     * test names them apart; each field the contract leaves out where it has nothing
     * to say (a course, a place, a move, a canceling, what it is to the caller, the words that say who it
     * is for) left out where it is null, and so with the agreement that `yours.missing` names.
     *
     * @param  array<string, mixed>  $event  The event, with nulls where the server leaves fields out.
     * @return array<string, mixed>
     */
    public static function given(array $event): array
    {
        if (! array_key_exists('whoCanCome', $event) && array_key_exists('audience', $event)) {
            $lines = is_array($event['ageLines'] ?? null) ? $event['ageLines'] : [];
            $event['whoCanCome'] = ['audience' => $event['audience'], 'ageLines' => $lines === [] ? [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']] : $lines];
        }
        unset($event['audience'], $event['ageLines']);
        foreach (['forWhom', 'description', 'type', 'course', 'categories', 'place', 'registration', 'seats', 'prices', 'priceFor', 'asks', 'ageLines', 'waiverAsked', 'over', 'move', 'cancellation', 'terms', 'yours'] as $field) {
            if (array_key_exists($field, $event) && $event[$field] === null) {
                unset($event[$field]);
            }
        }
        $missing = $event['yours']['missing'] ?? null;
        if (is_array($missing)) {
            foreach (['agreementKey', 'agreementVersionNumber'] as $field) {
                if (array_key_exists($field, $missing) && $missing[$field] === null) {
                    unset($event['yours']['missing'][$field]);
                }
            }
        }

        return $event;
    }

    /**
     * An event nobody registers for, as the server answers one: free, its seats not needed.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  \DateTimeImmutable  $starts  When it starts.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    public static function dropIn(string $word, string $title, \DateTimeImmutable $starts, array $fields = []): array
    {
        return self::event($word, $title, $starts, [
            'type' => 'generalEvent',
            'course' => null,
            'registration' => 'none',
            'seats' => ['limit' => null, 'left' => null, 'standing' => 'notNeeded', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'prices' => ['member' => self::money(0), 'nonmember' => self::money(0), 'materialsFee' => null],
            ...$fields,
        ]);
    }

    /**
     * A category as an event and listEventCategories name it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array{id: string, name: string}
     */
    public static function category(string $word, string $name): array
    {
        return ['id' => A::id($word), 'name' => $name];
    }

    /**
     * An amount in US dollars.
     *
     * @param  int  $amount  Minor units.
     * @return array{amount: int, currency: string}
     */
    public static function money(int $amount): array
    {
        return ['amount' => $amount, 'currency' => 'USD'];
    }
}
