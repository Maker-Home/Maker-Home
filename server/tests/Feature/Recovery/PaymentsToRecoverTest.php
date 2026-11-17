<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\Catalogue\QueueKey;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Queues\QueueRecordType;
use App\Enums\Recovery\RecoveryMethodRequestReason;
use App\Models\People\Person;
use App\Models\Recovery\MethodRequest;
use App\Models\Recovery\RecoveryCase;
use App\Services\Memberships\MembershipDays;
use App\Services\Recovery\MethodRequests;
use App\Services\Recovery\PaymentsToRecover;
use App\Services\Recovery\RecoveryCaseNotes;
use App\Services\Recovery\RecoveryHolds;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use Illuminate\Support\Facades\DB;

/**
 * The queue Payments to recover (docs/design.md QUE-3, PAY-26, PAY-49, R173, P6): the recovery part
 * declares it, and an open case comes to it on its day for a personal contact and leaves when a contact is
 * logged or it is held, coming back when a hold passes its day; a request to save a method comes to it on
 * its own day, counted from when it was asked, and leaves once a method is saved. Nothing is stored to say
 * an item is there.
 */
final class PaymentsToRecoverTest extends RecoveryTestCase
{
    public function test_the_recovery_part_declares_the_queue_for_the_membership_role(): void
    {
        $declared = $this->app->make(QueueDeclarations::class)->find(QueueKey::PaymentsToRecover);

        $this->assertNotNull($declared);
        $this->assertSame('Payments to recover', $declared->name);
        $this->assertSame(['Membership'], $declared->startingRoles);
        $this->assertInstanceOf(PaymentsToRecover::class, $declared->reader());
    }

    public function test_a_case_comes_on_its_day_for_a_contact_and_leaves_at_a_contact_logged(): void
    {
        $admin = $this->people->person();
        $payer = $this->people->person();
        $case = $this->openCase($this->ledgerRows->invoice($payer, [900], InvoiceLineType::Donation, forId: $this->unknownId()->value), null);
        $contactDay = $this->ledgerRows->day(7);

        $this->travel(6)->days();
        $before = $this->itemOf($case);
        $this->travel(1)->days();
        $item = $this->itemOf($case);

        $this->assertNull($before, 'Before its day it is not in the queue.');
        $this->assertNotNull($item, 'On its day it comes.');
        $this->assertSame(QueueRecordType::RecoveryCase, $item->type);
        $this->assertSame($payer->id, $item->person?->id);
        $this->assertSame($this->app->make(MembershipDays::class)->momentOf($contactDay)->getTimestamp(), $item->since->getTimestamp(), 'Since the start of its day.');
        $this->assertContains($case->public_id, $this->itemIds(), 'The whole queue holds it as find does.');
        DB::transaction(fn (): mixed => $this->app->make(RecoveryCaseNotes::class)->add($case, $admin, 'A note, no contact.', false));
        $this->assertNotNull($this->itemOf($case), 'A note that records no contact leaves it there.');
        DB::transaction(fn (): mixed => $this->app->make(RecoveryCaseNotes::class)->add($case, $admin, 'Called them.', true));
        $this->assertNull($this->itemOf($case), 'A contact logged takes it off.');
        $this->assertNotContains($case->public_id, $this->itemIds());
    }

    public function test_a_contact_logged_before_its_day_does_not_keep_a_case_off_the_queue(): void
    {
        $admin = $this->people->person();
        $case = $this->openCase($this->ledgerRows->invoice($this->people->person(), [900], InvoiceLineType::Donation, forId: $this->unknownId()->value), null);
        DB::transaction(fn (): mixed => $this->app->make(RecoveryCaseNotes::class)->add($case, $admin, 'Called them early.', true));

        $this->travel(7)->days();

        $this->assertNotNull($this->itemOf($case));
    }

    public function test_a_held_case_leaves_and_comes_back_when_its_hold_passes_its_day_and_a_paid_one_leaves(): void
    {
        $admin = $this->people->person();
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [900], InvoiceLineType::Donation, forId: $this->unknownId()->value);
        $case = $this->openCase($invoice, null);
        $this->travel(7)->days();
        $this->assertNotNull($this->itemOf($case));

        DB::transaction(fn (): mixed => $this->app->make(RecoveryHolds::class)->hold($case, $admin, 'Payday.', $this->ledgerRows->day(1)));
        $this->assertNull($this->itemOf($case), 'A hold in force takes it off.');
        $this->travel(2)->days();
        $this->assertNotNull($this->itemOf($case), 'Past its day, the hold holds it off no more.');
        $this->ledgerRows->pay($invoice);
        $this->assertNull($this->itemOf($case), 'Recovered, it leaves.');
    }

    public function test_a_request_to_save_a_method_comes_on_its_day_and_leaves_once_one_is_saved(): void
    {
        $person = $this->people->person();
        $request = $this->ask($person);

        $this->travel(6)->days();
        $before = $this->itemOf($request);
        $this->travel(1)->days();
        $item = $this->itemOf($request);

        $this->assertNull($before);
        $this->assertNotNull($item);
        $this->assertSame(QueueRecordType::MethodRequest, $item->type);
        $this->assertSame($person->id, $item->person?->id);
        $this->assertContains($request->public_id, $this->itemIds());
        $this->savedFake($person, $this->plugin);
        $this->assertNull($this->itemOf($request), 'A method saved takes it off.');
    }

    /**
     * The item of a case or a request, as the queue finds it now.
     *
     * @param  RecoveryCase|MethodRequest  $record  The record.
     */
    private function itemOf(RecoveryCase|MethodRequest $record): ?QueueFact
    {
        return $this->app->make(PaymentsToRecover::class)->find($record->publicId());
    }

    /**
     * The ids of every item of the queue now.
     *
     * @return list<string>
     */
    private function itemIds(): array
    {
        return array_map(static fn (QueueFact $fact): string => $fact->recordId->value, $this->app->make(PaymentsToRecover::class)->items());
    }

    /**
     * Ask a person to save a method, as an admin does.
     *
     * @param  Person  $person  The person.
     */
    private function ask(Person $person): MethodRequest
    {
        $made = DB::transaction(fn (): array => $this->app->make(MethodRequests::class)->start([$person], RecoveryMethodRequestReason::CardNotTakenOver, null));
        $this->assertInstanceOf(MethodRequest::class, $made[0]);

        return $made[0];
    }
}
