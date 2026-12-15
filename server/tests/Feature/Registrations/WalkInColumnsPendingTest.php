<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Programs\Program;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\Certifications;
use App\Services\Programs\ProgramCertifications;
use App\Services\Programs\Programs;
use App\Services\Registrations\CertificationsOnTheWay;
use App\Services\Registrations\WalkInCodeColumns;
use App\Support\Certifications\CertificationDetails;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * Registering while the migration of the walk-in codes is pending (docs/design.md EVT-40, EVT-3;
 * docs/codingStandards.md, Code survives a pending migration): the columns that name a code are taken
 * away inside a transaction that is rolled back, and the server's code, asked afresh whether they are
 * there, registers as it did before them. A member registers by saved method, and a visitor opens a
 * purchase and pays it, which asks the code a purchase holds; the roster names who let each in, as
 * someone who reads every registration reads it; and a registration made past a requirement is answered
 * as one, which asks whether it was made with a code.
 */
final class WalkInColumnsPendingTest extends WalkInsTestCase
{
    public function test_both_ways_of_registering_and_the_three_reads_work_while_the_columns_are_pending(): void
    {
        $details = $this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(0));
        $program = $this->app->make(Programs::class)->record($details->id);
        $this->assertInstanceOf(Program::class, $program);
        $session = $this->sessions->twoPriceClass($this->ground->area(), $this->category, $details, $this->at(10));
        $member = $this->member();
        [, $memberAs] = $this->signedIn(person: $member);
        [, $reader] = $this->signedIn([Permission::EventsRosterView, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        // Paid before, since a charge is carried out outside any transaction.
        $bought = $this->paid($this->answered($this->buyWith($session, null), 201, 'a visitor before'));

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE registrations DROP COLUMN walk_in_code_id');
                DB::statement('ALTER TABLE session_purchases DROP COLUMN walk_in_code_id');
            });
            $this->swap(WalkInCodeColumns::class, new WalkInCodeColumns($this->app->make(ConnectionResolverInterface::class)));

            $registered = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/registrations', ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member)], [...$memberAs, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
            $this->answered($registered, 201, 'a member by saved method');
            $opened = $this->answered($this->buyWith($session, null), 201, 'a visitor opens a purchase');
            $checkout = $this->callOperation('POST', '/api/v1/purchases/'.$opened->json('purchase.id').'/checkouts', ['secret' => $opened->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $opened->json('purchase.id'))], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value]);
            $this->answered($checkout, 201, 'the visitor begins to pay, which asks the code the purchase holds');

            $roster = $this->answered($this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $reader), 200, 'the roster');
            $this->assertNotSame([], (array) $roster->json('items'));
            $this->assertSame([], array_filter(array_column((array) $roster->json('items'), 'walkInBy')), 'Nobody was let in with a code.');

            $required = $this->app->make(Certifications::class)->create(new CertificationDetails('Sample certification '.bin2hex(random_bytes(3)), '', null, null, 60, 90, [], null, null));
            $this->assertInstanceOf(Certification::class, $required);
            $this->app->make(ProgramCertifications::class)->setRequired($program, [$required]);
            $this->assertTrue($this->app->make(CertificationsOnTheWay::class)->takenWithout($bought), 'Made past the requirement, and with no code.');
        } finally {
            DB::rollBack();
        }
    }
}
