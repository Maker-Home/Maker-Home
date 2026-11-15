<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\PaymentReports\Dispute;
use App\Models\PaymentReports\DisputeNote;
use App\Models\PaymentReports\RefundOrder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * Moves the payment reports part's references to a person merged into another (docs/design.md MEM-14): the
 * payer of a refund and of a dispute, which move with the payment and the charge the ledger and the
 * payments part move, the admin who ordered or confirmed a refund, and the admin who noted a dispute.
 */
final readonly class PaymentReportsReferenceHolder implements PersonReferenceHolder
{
    /**
     * Nothing here stops a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move every reference to the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from->id, $merge->to->id];
        foreach (RefundOrder::query()->where('person_id', $from)->orWhere('ordered_by_person_id', $from)->orWhere('confirmed_by_person_id', $from)->orderBy('id')->get() as $order) {
            if ($order->person_id === $from) {
                $order->person_id = $to;
            }
            if ($order->ordered_by_person_id === $from) {
                $order->ordered_by_person_id = $to;
            }
            if ($order->confirmed_by_person_id === $from) {
                $order->confirmed_by_person_id = $to;
            }
            $order->save();
        }
        foreach (Dispute::query()->where('person_id', $from)->orderBy('id')->get() as $dispute) {
            $dispute->movePersonReference('person_id', $merge);
        }
        foreach (DisputeNote::query()->where('written_by_person_id', $from)->orderBy('id')->get() as $note) {
            $note->movePersonReference('written_by_person_id', $merge);
        }
    }
}
