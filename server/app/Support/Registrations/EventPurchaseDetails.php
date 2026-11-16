<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\Events\EventPriceFor;
use App\Support\Memberships\Money;
use App\Support\People\EmergencyContact;

/**
 * What a purchase of seats keeps of its own until it is completed (docs/design.md EVT-4, AGE-6, R419):
 * whether the buyer takes a seat, what a buyer nobody signed in typed of themselves and their children,
 * the children on record a buyer signed in named, how many guests the buyer brings, and each seat's price as it was given, by attendee, with
 * the attendee each of the purchase's lines is for. An attendee is 0 for the buyer and 1 on for each child
 * in the order sent, as the purchase's agreements number them. It is kept by the purchases part under the
 * keyring with the name and email typed, never in a record, and is gone once the purchase is completed.
 */
final readonly class EventPurchaseDetails
{
    /**
     * @param  bool  $attends  Whether the buyer takes a seat.
     * @param  ?\DateTimeImmutable  $dateOfBirth  The buyer's day of birth typed; null for none.
     * @param  ?EmergencyContact  $emergencyContact  The emergency contact typed; null for none.
     * @param  list<TypedChild>  $typedChildren  The children typed.
     * @param  list<string>  $childIds  The public ids of the children on record a buyer signed in named.
     * @param  array<int, EventPriceFor>  $priceFor  How each attendee's seat was priced, by attendee.
     * @param  array<int, Money>  $prices  Each attendee's seat's price, by attendee.
     * @param  list<int>  $lineAttendees  The attendee each line of the purchase is for, in the lines' order.
     * @param  int  $guestCount  How many guests the buyer brings, each taking a seat and none named.
     */
    public function __construct(
        public bool $attends,
        public ?\DateTimeImmutable $dateOfBirth,
        public ?EmergencyContact $emergencyContact,
        public array $typedChildren,
        public array $childIds,
        public array $priceFor,
        public array $prices,
        public array $lineAttendees,
        public int $guestCount = 0,
    ) {}

    /**
     * The attendees who take a seat, in order: the buyer where they attend, then each child.
     *
     * @return list<int>
     */
    public function seated(): array
    {
        return array_keys($this->priceFor);
    }

    /**
     * The details as the purchases part keeps them.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'attends' => $this->attends,
            'dateOfBirth' => $this->dateOfBirth?->format('Y-m-d'),
            'emergencyContact' => $this->emergencyContact === null ? null : ['name' => $this->emergencyContact->name, 'phone' => $this->emergencyContact->phone, 'relationship' => $this->emergencyContact->relationship],
            'children' => array_map(static fn (TypedChild $child): array => ['name' => $child->name, 'dateOfBirth' => $child->dateOfBirth->format('Y-m-d')], $this->typedChildren),
            'childIds' => $this->childIds,
            'seats' => array_map(fn (int $attendee): array => ['attendee' => $attendee, 'priceFor' => $this->priceFor[$attendee]->value, 'amount' => $this->prices[$attendee]->amount, 'currency' => $this->prices[$attendee]->currency], $this->seated()),
            'lineAttendees' => $this->lineAttendees,
            'guestCount' => $this->guestCount,
        ];
    }

    /**
     * The details as the purchases part kept them.
     *
     * @param  array<string, mixed>  $kept  What {@see toArray()} gave.
     *
     * @throws \UnexpectedValueException When what was kept is not of this shape.
     */
    public static function fromArray(array $kept): self
    {
        $contact = $kept['emergencyContact'] ?? null;
        $children = [];
        foreach (self::listOf($kept, 'children') as $child) {
            $children[] = new TypedChild(self::text($child, 'name'), self::day(self::text($child, 'dateOfBirth')));
        }
        $priceFor = [];
        $prices = [];
        foreach (self::listOf($kept, 'seats') as $seat) {
            $attendee = is_int($seat['attendee'] ?? null) ? $seat['attendee'] : throw new \UnexpectedValueException('A seat names its attendee.');
            $priceFor[$attendee] = EventPriceFor::from(self::text($seat, 'priceFor'));
            $prices[$attendee] = new Money(is_int($seat['amount'] ?? null) ? $seat['amount'] : 0, self::text($seat, 'currency'));
        }

        return new self(
            ($kept['attends'] ?? null) === true,
            is_string($kept['dateOfBirth'] ?? null) ? self::day($kept['dateOfBirth']) : null,
            is_array($contact) ? new EmergencyContact(self::text($contact, 'name'), self::text($contact, 'phone'), is_string($contact['relationship'] ?? null) ? $contact['relationship'] : null) : null,
            $children,
            array_values(array_filter(is_array($kept['childIds'] ?? null) ? $kept['childIds'] : [], 'is_string')),
            $priceFor,
            $prices,
            array_values(array_filter(is_array($kept['lineAttendees'] ?? null) ? $kept['lineAttendees'] : [], 'is_int')),
            is_int($kept['guestCount'] ?? null) ? $kept['guestCount'] : 0,
        );
    }

    /**
     * A list of arrays kept under a key.
     *
     * @param  array<string, mixed>  $kept  What was kept.
     * @param  string  $key  The key.
     * @return list<array<array-key, mixed>>
     */
    private static function listOf(array $kept, string $key): array
    {
        $list = $kept[$key] ?? [];

        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    /**
     * A text kept under a key.
     *
     * @param  array<array-key, mixed>  $kept  What was kept.
     * @param  string  $key  The key.
     *
     * @throws \UnexpectedValueException Where it is not a text.
     */
    private static function text(array $kept, string $key): string
    {
        $value = $kept[$key] ?? null;

        return is_string($value) ? $value : throw new \UnexpectedValueException("What a purchase of seats kept has no {$key}.");
    }

    /**
     * A day kept as `Y-m-d`.
     *
     * @param  string  $day  The day.
     *
     * @throws \UnexpectedValueException Where it is not a day.
     */
    private static function day(string $day): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC')) ?: throw new \UnexpectedValueException('What a purchase of seats kept holds a day that is not one.');
    }
}
