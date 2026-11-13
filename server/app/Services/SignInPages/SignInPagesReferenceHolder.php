<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\SignInPages\Password;
use App\Models\SignInPages\SignInLink;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The sign-in pages' references to people, for a merge (docs/design.md MEM-14, MEM-20): passwords and
 * links. The password that goes with the sign-in the merge keeps is the kept person's, and the other is
 * removed; a merge that keeps no sign-in keeps no password. Every link of either person not yet used is
 * used up, so no link sent before the merge opens the kept record, and the merged person's links are
 * moved to the person kept, all through the audit path.
 */
final readonly class SignInPagesReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  ClockInterface  $clock  When the links are used up.
     */
    public function __construct(private ClockInterface $clock) {}

    /**
     * Nothing here stands in the way of a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Keep the password of the sign-in kept, use up both people's links, and move the merged person's.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $kept = Password::query()->where('person_id', $merge->to->id)->lockForUpdate()->first();
        $merged = Password::query()->where('person_id', $merge->from->id)->lockForUpdate()->first();
        if ($merge->keepSignInOf === null || $merge->keepsSignInOfMerged()) {
            $kept?->delete();
        }
        if ($merged !== null) {
            if ($merge->keepsSignInOfMerged()) {
                $merged->person_id = $merge->to->id;
                $merged->save();
            } else {
                $merged->delete();
            }
        }
        foreach (SignInLink::query()->whereIn('person_id', [$merge->from->id, $merge->to->id])->orderBy('id')->lockForUpdate()->get() as $link) {
            if ($link->used_at === null) {
                $link->used_at = $now;
            }
            $link->person_id = $merge->to->id;
            if ($link->isDirty()) {
                $link->save();
            }
        }
    }
}
