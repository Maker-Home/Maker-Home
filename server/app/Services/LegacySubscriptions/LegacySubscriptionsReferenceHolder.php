<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * Moves the legacy subscriptions part's references to a person merged into another (docs/design.md
 * MEM-14): the person a subscription pays for. A held payment names nobody.
 */
final readonly class LegacySubscriptionsReferenceHolder implements PersonReferenceHolder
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
        foreach (LegacySubscription::query()->where('person_id', $merge->from->id)->orderBy('id')->get() as $subscription) {
            $subscription->person_id = $merge->to->id;
            $subscription->save();
        }
    }
}
