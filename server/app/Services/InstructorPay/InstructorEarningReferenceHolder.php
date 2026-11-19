<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\InstructorPay\InstructorEarningQuestion;
use App\Models\InstructorPay\InstructorPayment;
use App\Models\InstructorPay\InstructorPaymentVoid;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references of what instructors earned, and of what they were paid, to people, for a merge
 * (docs/design.md MEM-14): a line names its instructor and who made it by hand, an approval who gave it, a
 * payment its instructor and who recorded it, a payment's void who voided it, and a question on a line who
 * asked it and who answered it; each moves to the person kept and nothing else changes, so a person merged
 * keeps every line, payment and question of both, read together.
 */
final readonly class InstructorEarningReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     */
    public function __construct(private PayArrangementTables $tables) {}

    /**
     * A merge is never refused for a line.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move each column that names the person merged, through the audit path.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        if (! $this->tables->earningsAreThere()) {
            return;
        }
        foreach (InstructorEarning::personColumns() as $column) {
            foreach (InstructorEarning::query()->where($column, $merge->from->id)->orderBy('id')->get()->all() as $line) {
                $line->movePersonReference($column, $merge);
            }
        }
        foreach (InstructorEarningApproval::query()->where('approved_by_person_id', $merge->from->id)->orderBy('id')->get()->all() as $approval) {
            $approval->movePersonReference('approved_by_person_id', $merge);
        }
        if ($this->tables->questionsAreThere()) {
            foreach (InstructorEarningQuestion::personColumns() as $column) {
                foreach (InstructorEarningQuestion::query()->where($column, $merge->from->id)->orderBy('id')->get()->all() as $question) {
                    $question->movePersonReference($column, $merge);
                }
            }
        }
        if (! $this->tables->paymentsAreThere()) {
            return;
        }
        foreach (InstructorPayment::personColumns() as $column) {
            foreach (InstructorPayment::query()->where($column, $merge->from->id)->orderBy('id')->get()->all() as $payment) {
                $payment->movePersonReference($column, $merge);
            }
        }
        foreach (InstructorPaymentVoid::query()->where('voided_by_person_id', $merge->from->id)->orderBy('id')->get()->all() as $void) {
            $void->movePersonReference('voided_by_person_id', $merge);
        }
    }
}
