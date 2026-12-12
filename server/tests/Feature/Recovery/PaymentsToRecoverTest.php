<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\Catalogue\TaskListKey;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Recovery\RecoveryCase;
use App\Services\Memberships\MembershipDays;
use App\Services\Recovery\PaymentsToRecover;
use App\Services\Recovery\RecoveryCaseNotes;
use App\Services\Recovery\RecoveryHolds;
use App\Support\ActedBy;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\Facades\DB;

/**
 * The task list Payments to recover (docs/design.md QUE-3, PAY-26, R173, P6): the recovery part declares
 * it, and an open case comes to it on its day for a personal contact and leaves when a contact is logged
 * or it is held, coming back when a hold passes its day. Nothing is stored to say an item is there.
 */
final class PaymentsToRecoverTest extends RecoveryTestCase
{
    public function test_the_recovery_part_declares_the_task_list_for_the_membership_role(): void
    {
        $declared = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::PaymentsToRecover);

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

        $this->assertNull($before, 'Before its day it is not in the list.');
        $this->assertNotNull($item, 'On its day it comes.');
        $this->assertSame(TaskRecordType::RecoveryCase, $item->type);
        $this->assertSame($payer->id, $item->person?->id);
        $this->assertSame($this->app->make(MembershipDays::class)->momentOf($contactDay)->getTimestamp(), $item->since->getTimestamp(), 'Since the start of its day.');
        $this->assertContains($case->public_id, $this->itemIds(), 'the whole list holds it as find does.');
        DB::transaction(fn (): mixed => $this->app->make(RecoveryCaseNotes::class)->add($case, ActedBy::person($admin), 'A note, no contact.', false));
        $this->assertNotNull($this->itemOf($case), 'A note that records no contact leaves it there.');
        DB::transaction(fn (): mixed => $this->app->make(RecoveryCaseNotes::class)->add($case, ActedBy::person($admin), 'Called them.', true));
        $this->assertNull($this->itemOf($case), 'A contact logged takes it off.');
        $this->assertNotContains($case->public_id, $this->itemIds());
    }

    public function test_a_contact_logged_before_its_day_does_not_keep_a_case_off_the_task_list(): void
    {
        $admin = $this->people->person();
        $case = $this->openCase($this->ledgerRows->invoice($this->people->person(), [900], InvoiceLineType::Donation, forId: $this->unknownId()->value), null);
        DB::transaction(fn (): mixed => $this->app->make(RecoveryCaseNotes::class)->add($case, ActedBy::person($admin), 'Called them early.', true));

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

        DB::transaction(fn (): mixed => $this->app->make(RecoveryHolds::class)->hold($case, ActedBy::person($admin), 'Payday.', $this->ledgerRows->day(1)));
        $this->assertNull($this->itemOf($case), 'A hold in force takes it off.');
        $this->travel(2)->days();
        $this->assertNotNull($this->itemOf($case), 'Past its day, the hold holds it off no more.');
        $this->ledgerRows->pay($invoice);
        $this->assertNull($this->itemOf($case), 'Recovered, it leaves.');
    }

    /**
     * The item of a case, as the task list finds it now.
     *
     * @param  RecoveryCase  $case  The case.
     */
    private function itemOf(RecoveryCase $case): ?TaskDetails
    {
        return $this->app->make(PaymentsToRecover::class)->find($case->publicId());
    }

    /**
     * The ids of every item of the task list now.
     *
     * @return list<string>
     */
    private function itemIds(): array
    {
        return array_map(static fn (TaskDetails $detail): string => $detail->recordId->value, $this->app->make(PaymentsToRecover::class)->list());
    }
}
