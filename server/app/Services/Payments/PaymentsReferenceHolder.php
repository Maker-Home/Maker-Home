<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Models\Payments\Charge;
use App\Models\Payments\PaymentMethod;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The payments part's references to people, for a merge (docs/design.md MEM-14, PAY-46): whose a saved
 * method is, whose money a charge is, and the admin who ordered a charge. Each is moved to the person kept
 * through the row's audit path. A person has one saved method, so where both people have one the person
 * kept keeps their own, and the other is ended and its removal at its payment company ordered, in the merge's
 * transaction. Nothing here stops a merge.
 */
final readonly class PaymentsReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  PaymentMethods  $methods  Ends a second saved method and orders its removal.
     */
    public function __construct(private PaymentMethods $methods) {}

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
        $merged = $this->methods->savedFor($merge->from);
        if ($merged !== null && $this->methods->savedFor($merge->to) !== null) {
            $this->methods->end($merged, PaymentsMethodEnd::Merged);
            $this->methods->orderRemoval($merged);
        }
        foreach (PaymentMethod::query()->where('person_id', $from)->orderBy('id')->get() as $method) {
            $method->person_id = $to;
            $method->save();
        }
        foreach (Charge::query()->where('person_id', $from)->orWhere('ordered_by_person_id', $from)->orderBy('id')->get() as $charge) {
            if ($charge->person_id === $from) {
                $charge->person_id = $to;
            }
            if ($charge->ordered_by_person_id === $from) {
                $charge->ordered_by_person_id = $to;
            }
            $charge->save();
        }
    }
}
