<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\Certifications;
use App\Services\Courses\CourseCertifications;
use App\Services\Courses\Courses;
use App\Services\Registrations\CertificationsOnTheWay;
use App\Services\Registrations\EventWalkInCodeColumns;
use App\Support\Certifications\CertificationFacts;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * Registering while the migration of the event walk-in codes is pending (docs/design.md EVT-40, EVT-3;
 * docs/codingStandards.md, Code survives a pending migration): the columns that name a code are taken
 * away inside a transaction that is rolled back, and the server's code, asked afresh whether they are
 * there, registers as it did before them. A member registers by saved method, and a visitor opens a
 * purchase and pays it, which asks the code a purchase holds; the roster names who let each in, as
 * someone who reads every registration reads it; and a registration made past a requirement is answered
 * as one, which asks whether it was made with a code.
 */
final class EventWalkInColumnsPendingTest extends EventWalkInsTestCase
{
    public function test_both_ways_of_registering_and_the_three_reads_work_while_the_columns_are_pending(): void
    {
        $facts = $this->ground->twoPriceCourse($this->money(3000), $this->money(4500), $this->money(0));
        $course = $this->app->make(Courses::class)->record($facts->id);
        $this->assertInstanceOf(Course::class, $course);
        $event = $this->events->twoPriceClass($this->ground->area(), $this->category, $facts, $this->at(10));
        $member = $this->member();
        [, $memberAs] = $this->signedIn(person: $member);
        [, $reader] = $this->signedIn([Permission::EventsEventRosterView, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        // Paid before, since a charge is carried out outside any transaction.
        $bought = $this->paid($this->answered($this->buyWith($event, null), 201, 'a visitor before'));

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE event_registrations DROP COLUMN event_walk_in_code_id');
                DB::statement('ALTER TABLE event_purchases DROP COLUMN event_walk_in_code_id');
            });
            $this->app->instance(EventWalkInCodeColumns::class, new EventWalkInCodeColumns($this->app->make(ConnectionResolverInterface::class)));

            $registered = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/eventRegistrations', ['eventId' => $event->public_id, ...$this->shownTotal($event, $member)], [...$memberAs, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
            $this->answered($registered, 201, 'a member by saved method');
            $opened = $this->answered($this->buyWith($event, null), 201, 'a visitor opens a purchase');
            $checkout = $this->callOperation('POST', '/api/v1/purchases/'.$opened->json('purchase.id').'/checkouts', ['secret' => $opened->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $opened->json('purchase.id'))], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value]);
            $this->answered($checkout, 201, 'the visitor begins to pay, which asks the code the purchase holds');

            $roster = $this->answered($this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $reader), 200, 'the roster');
            $this->assertNotSame([], (array) $roster->json('items'));
            $this->assertSame([], array_filter(array_column((array) $roster->json('items'), 'walkInBy')), 'Nobody was let in with a code.');

            $required = $this->app->make(Certifications::class)->create(new CertificationFacts('Sample certification '.bin2hex(random_bytes(3)), '', null, null, 60, 90, [], null, null, true));
            $this->assertInstanceOf(Certification::class, $required);
            $this->app->make(CourseCertifications::class)->setRequired($course, [$required]);
            $this->assertTrue($this->app->make(CertificationsOnTheWay::class)->takenWithout($bought), 'Made past the requirement, and with no code.');
        } finally {
            DB::rollBack();
        }
    }
}
