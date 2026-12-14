<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The calendar's answers as listEvents, listAreaBusyTimes and listEventCategories give them, for the tests of the calendar's
 * pages and of its lines, in placeholder words. A test scripts each through a transport that holds it to
 * the contract. Every moment is counted from the moment a test gives.
 */
final class CalendarAnswers
{
    /** How the API writes a moment. */
    public const string MOMENT = 'Y-m-d\TH:i:s\Z';

    /** The practice class's id, as the server gives it. */
    public const string PRACTICE = 'practiceClass000000000';

    /** Its meeting's id. */
    public const string PRACTICE_MEETING = 'practiceMeeting0000000';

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
                'etag' => '"r6644c9a55dd376ee2f01a9c1bcda90c1"',
                'startsAt' => $begins->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT),
                'endsAt' => $begins->modify('+2 hours')->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT),
                'day' => $begins->setTimezone(new \DateTimeZone($zone))->format('Y-m-d'),
            ];
        }

        return self::given(array_replace([
            'id' => A::id($word),
            'etag' => '"r0e4a98a34a5321ad8d38a3844fa39001"',
            'title' => $title,
            'description' => 'A sample description.',
            'type' => 'class',
            'course' => ['id' => A::id('course'), 'etag' => '"ra0ec854759d61788ed30f63c514af78b"', 'name' => 'Sample course'],
            'categories' => [self::category('category', 'Sample category')],
            'audience' => 'everyone',
            'place' => ['type' => 'area', 'area' => ['id' => A::id('area'), 'etag' => '"ra7d0a1cdb5d01d10b1fbc6eb116a9f23"', 'name' => 'Area one'], 'address' => null, 'words' => null],
            'meetings' => $times,
            'registration' => 'here',
            'seats' => ['limit' => 8, 'left' => 8, 'status' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'pricingLevels' => PricingLevelAnswers::one(self::money(2000), self::money(3500), null),
            'priceFor' => 'nonmember',
            'asks' => [],
            'ageLines' => [],
            'agreementsAsked' => false,
            'whole' => true,
            'over' => false,
            'move' => null,
            'cancellation' => null,
            'terms' => ['cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'fullRefundUntil' => null, 'registrationClosesAt' => null, 'registrationClosesHoursBefore' => 0], 'yours' => null,
        ], $fields));
    }

    /**
     * The practice class as listEvents and readEvent answer it to its instructor (docs/design.md EVT-48): a class
     * like any other, under the practice class's own ids, one meeting today that started minutes ago, which the
     * instructor may take the attendance of.
     *
     * @param  \DateTimeImmutable  $starts  When its meeting started.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    public static function practice(\DateTimeImmutable $starts, array $fields = []): array
    {
        $event = self::event('practice', 'Practice class', $starts, [
            'id' => self::PRACTICE,
            'etag' => '"rabefd09d4e78fe5618101d8da66330cb"',
            'priceFor' => 'member',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => true, 'maySetLinks' => true, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true],
            'registeredCount' => 6,
            ...$fields,
        ]);
        $event['meetings'][0]['id'] = self::PRACTICE_MEETING;

        return $event;
    }

    /**
     * An event's answer as the server writes it: who it is for and its age lines in who can come, where a
     * test names them apart; each field the contract leaves out where it has nothing
     * to say (a course, a place, a move, a canceling, what it is to the caller, the words that say who it
     * is for) left out where it is null.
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
        foreach (['forWhom', 'description', 'type', 'course', 'categories', 'place', 'registration', 'seats', 'prices', 'priceFor', 'asks', 'ageLines', 'agreementsAsked', 'agreements', 'over', 'move', 'cancellation', 'terms', 'yours'] as $field) {
            if (array_key_exists($field, $event) && $event[$field] === null) {
                unset($event[$field]);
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
            'seats' => ['limit' => null, 'left' => null, 'status' => 'notNeeded', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'pricingLevels' => PricingLevelAnswers::one(self::money(0), self::money(0), null),
            ...$fields,
        ]);
    }

    /**
     * A time an area is taken by a private event, as listAreaBusyTimes answers it: the area and the times
     * alone.
     *
     * @param  string  $area  The area's name.
     * @param  \DateTimeImmutable  $starts  When it is taken from.
     * @param  int  $hours  How many hours it is taken.
     * @param  string  $zone  The organization's time zone, in which its day is told.
     * @return array<string, mixed>
     */
    public static function busyTime(string $area, \DateTimeImmutable $starts, int $hours = 3, string $zone = 'UTC'): array
    {
        return [
            'etag' => '"l5b1e0c3f9a2d4e6f8a0b1c2d3e4f5a6b"',
            'area' => ['id' => A::id('busyArea'), 'etag' => '"ra7d0a1cdb5d01d10b1fbc6eb116a9f23"', 'name' => $area],
            'startsAt' => $starts->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT),
            'endsAt' => $starts->modify('+'.$hours.' hours')->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT),
            'day' => $starts->setTimezone(new \DateTimeZone($zone))->format('Y-m-d'),
        ];
    }

    /**
     * A category as an event names it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array{id: string, etag: string, name: string}
     */
    public static function category(string $word, string $name): array
    {
        return ['id' => A::id($word), 'etag' => '"r0e4a98a34a5321ad8d38a3844fa39001"', 'name' => $name];
    }

    /**
     * A category as listEventCategories answers it: as an event names it, with how many coming events do.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  int  $comingEventCount  How many coming events name it.
     * @return array{id: string, etag: string, name: string, comingEventCount: int}
     */
    public static function listedCategory(string $word, string $name, int $comingEventCount = 0): array
    {
        return ['etag' => '"raba16292639ecfc9b23e8f5168ef8f19"', ...self::category($word, $name), 'comingEventCount' => $comingEventCount];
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

    /**
     * The person's confirmed registration for the event, as readEventRegistration answers it, which an
     * event's `yours` carries as its `registration`.
     *
     * @return array<string, mixed>
     */
    public static function registrationRead(): array
    {
        return [
            'id' => A::id('registration'),
            'etag' => '"rf087cd7989d9d30f4d09f2de659e3f77"', 'event' => ['id' => A::id('event'), 'etag' => '"ra5bdf2c785f136029101715d4b80212e"', 'name' => 'Sample class'],
            'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => A::personSummary('signedIn', 'Sample Member'), 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => self::money(16000), 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT,
            'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => true, 'eventStartsAt' => null, 'mayCancelUntil' => null, 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'classReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ];
    }

    /**
     * The person's registration as an event's `yours` carries it: the registration's read
     * ({@see registrationRead()}) with what the test says of it, and a version tag of its own id.
     *
     * @param  string  $registrationId  Its id.
     * @param  ?string  $state  Where it stands; null for confirmed.
     * @param  bool  $mayCancel  Whether the server says they may cancel it now.
     * @param  ?string  $fullRefundUntil  Until when a cancel of it gives back everything; null for none.
     * @param  array<array-key, mixed>  $restsOn  What it rests on.
     * @param  array<array-key, mixed>  $linked  Their registrations linked to it.
     * @param  ?array<string, mixed>  $noShow  It as a no-show; null for none.
     * @return array<string, mixed>
     */
    public static function yoursRegistration(string $registrationId, ?string $state = null, bool $mayCancel = true, ?string $fullRefundUntil = null, array $restsOn = [], array $linked = [], ?array $noShow = null): array
    {
        return [...self::registrationRead(), 'id' => $registrationId, 'etag' => '"r'.md5($registrationId).'"', 'state' => $state ?? 'confirmed', 'mayCancel' => $mayCancel, 'fullRefundUntil' => $fullRefundUntil,
            'restsOn' => $restsOn, 'linked' => $linked, 'noShow' => $noShow];
    }

    /**
     * Another person the caller may register, as `yours.others` answers them.
     *
     * @param  array<string, mixed>  $person  The person, as a person summary.
     * @param  bool  $under18  Whether they are under 18.
     * @param  bool  $mayRegister  Whether registering them now would pass every check.
     * @param  ?string  $code  What is missing; null for nothing.
     * @param  string  $words  Its words.
     * @return array<string, mixed>
     */
    public static function other(array $person, bool $under18 = false, bool $mayRegister = true, ?string $code = null, string $words = ''): array
    {
        return ['person' => $person, 'under18' => $under18, 'mayRegister' => $mayRegister, 'missing' => $code === null ? null : ['code' => $code, 'words' => $words]];
    }
}
