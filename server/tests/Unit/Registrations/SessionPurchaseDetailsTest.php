<?php

declare(strict_types=1);

namespace Tests\Unit\Registrations;

use App\Enums\Sessions\SessionPriceFor;
use App\Support\Memberships\Money;
use App\Support\Registrations\SessionPurchaseDetails;
use App\Support\Registrations\TypedAttendee;
use App\Support\Registrations\TypedChild;
use PHPUnit\Framework\TestCase;

/**
 * What a purchase of seats keeps of its own (docs/design.md EVT-4, AGE-6): it is read back as it was kept,
 * seats in the order of their attendees, and a shape that is not its own is refused rather than guessed.
 */
final class SessionPurchaseDetailsTest extends TestCase
{
    public function test_the_details_are_read_back_as_they_were_kept(): void
    {
        $born = (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->modify('-30 years');
        $details = new SessionPurchaseDetails(
            false,
            $born,
            [new TypedChild('Sample Child', $born->modify('+20 years')), new TypedChild('Another Child', $born->modify('+24 years'))],
            [],
            [1 => SessionPriceFor::Nonmember, 2 => SessionPriceFor::Nonmember],
            [1 => new Money(3000, 'USD'), 2 => new Money(1500, 'USD')],
            [1, 1, 2, 2],
        );

        $read = SessionPurchaseDetails::fromArray($details->toArray());

        $this->assertFalse($read->attends);
        $this->assertSame($born->format('Y-m-d'), $read->dateOfBirth?->format('Y-m-d'));
        $this->assertSame($born->modify('+24 years')->format('Y-m-d'), $read->typedChildren[1]->dateOfBirth->format('Y-m-d'));
        $this->assertSame(['Sample Child', 'Another Child'], array_map(static fn (TypedChild $child): string => $child->name, $read->typedChildren));
        $this->assertSame([1, 2], $read->seated(), 'A buyer who does not attend takes no seat.');
        $this->assertSame(1500, $read->prices[2]->amount);
        $this->assertSame(SessionPriceFor::Nonmember, $read->priceFor[1]);
        $this->assertSame([1, 1, 2, 2], $read->lineAttendees);
    }

    public function test_an_emergency_contact_kept_by_a_purchase_opened_before_is_ignored(): void
    {
        $kept = (new SessionPurchaseDetails(true, null, [], [], [0 => SessionPriceFor::Nonmember], [0 => new Money(3000, 'USD')], [0]))->toArray();
        $this->assertArrayNotHasKey('emergencyContact', $kept, 'No emergency contact is kept.');

        $read = SessionPurchaseDetails::fromArray([...$kept, 'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '555-0100', 'relationship' => 'friend']]);

        $this->assertSame([0], $read->seated(), 'The purchase reads as it would without it.');
        $this->assertSame(3000, $read->prices[0]->amount);
        $this->assertArrayNotHasKey('emergencyContact', $read->toArray());
    }

    public function test_a_shape_that_is_not_its_own_is_refused(): void
    {
        $this->expectException(\UnexpectedValueException::class);

        SessionPurchaseDetails::fromArray(['children' => [['name' => 'Sample Child']]]);
    }

    public function test_a_person_typed_is_never_saved_and_carries_the_day_of_birth_typed(): void
    {
        $born = (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->modify('-40 years');
        $typed = (new TypedAttendee('Sample Buyer', $born, true, 'dateOfBirth'))->asTyped();

        $this->assertFalse($typed->exists);
        $this->assertSame($born->format('Y-m-d'), $typed->date_of_birth);
        $this->assertNull((new TypedAttendee('Sample Buyer', null, true, 'dateOfBirth'))->asTyped()->date_of_birth);
    }
}
