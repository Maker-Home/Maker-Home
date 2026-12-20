<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\People\ContactPointType;
use App\Models\People\ContactPoint;
use App\Services\Audit\AuditRecordNames;
use App\Support\Audit\RecordParent;
use Illuminate\Support\Facades\DB;

/**
 * The audit trail names a contact point by its type and what it is for, under its person, never by its address
 * (docs/design.md AUD-7, AUD-9).
 */
final class ContactPointNamesTest extends PeopleTestCase
{
    public function test_a_contact_point_is_named_by_its_type_and_what_it_is_for_under_its_person(): void
    {
        $person = $this->fixture->person();
        $point = new ContactPoint(['person_id' => $person->id, 'type' => ContactPointType::Email, 'value' => 'named.point@example.org', 'for_messages' => false, 'for_sign_in' => false]);
        $phone = new ContactPoint(['person_id' => $person->id, 'type' => ContactPointType::Phone, 'value' => '555-0100', 'for_messages' => false, 'for_sign_in' => false]);
        DB::transaction(static function () use ($person, $point, $phone): void {
            (new ContactPoint)->newQuery()->where('person_id', $person->id)->get()->each(static fn (ContactPoint $held): bool => $held->update(['for_messages' => false, 'for_sign_in' => false]));
            $point->save();
            $phone->save();
        });
        $nameOf = function (ContactPoint $point): ?string {
            return $this->app->make(AuditRecordNames::class)->of(['contactPoint' => [$point->public_id]])->name('contactPoint', $point->public_id);
        };
        $named = [];
        foreach ([[true, true], [true, false], [false, true], [false, false]] as [$signIn, $messages]) {
            DB::transaction(static fn (): bool => $point->update(['for_sign_in' => $signIn, 'for_messages' => $messages]));
            $named[] = $nameOf($point);
        }

        $this->assertSame(['Email address for sign-in and messages', 'Email address for sign-in', 'Email address for messages', 'Email address'], $named);
        $this->assertSame('Phone number', $nameOf($phone));
        $read = $this->app->make(AuditRecordNames::class)->of(['contactPoint' => [$point->public_id], 'person' => [$person->public_id]]);
        $this->assertEquals(new RecordParent('person', $person->public_id, $read->name('person', $person->public_id)), $read->parent('contactPoint', $point->public_id));
    }
}
