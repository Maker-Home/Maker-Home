<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Referrals\Referral;
use App\Models\Referrals\ReferralCode;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * The referrals part's references to people, for a merge (docs/design.md MEM-14, REF-1): the referrals each
 * person made and the one they joined by move to the person kept, and the codes. Each row moves through its
 * own audit path, and a row that would then say nothing or say twice what another says is removed through
 * it too.
 *
 * A referral whose two people become one is removed where it is not settled; one settled stays as it was,
 * since its reward was given. Where both people were referred, the referral settled is kept, or else the
 * earlier, and the other is removed. The person kept keeps their own code, or takes the merged person's
 * where they had none; the other code is removed.
 */
final readonly class ReferralReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(private LoggerInterface $log) {}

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
        $this->moveReferred($from, $to);
        foreach (Referral::query()->where('referrer_person_id', $from)->orderBy('id')->get() as $made) {
            if ($made->referred_person_id === $to && ! $made->isSettled()) {
                $made->delete();
                $this->log->info('A referral whose two people were merged into one was removed', ['referralId' => $made->public_id]);

                continue;
            }
            $made->referrer_person_id = $to;
            $made->save();
        }
        $this->moveCode($from, $to);
    }

    /**
     * Move the referral the merged person joined by: where both were referred, the one settled is kept, or
     * else the earlier, and the other is removed; a referral of the kept person by the merged one, which
     * would refer a person to themselves, is removed where it is not settled.
     *
     * @param  int  $from  The merged person's row key.
     * @param  int  $to  The kept person's row key.
     */
    private function moveReferred(int $from, int $to): void
    {
        $theirs = Referral::query()->where('referred_person_id', $from)->first();
        $kept = Referral::query()->where('referred_person_id', $to)->first();
        if ($kept !== null && $kept->referrer_person_id === $from && ! $kept->isSettled()) {
            $kept->delete();
            $this->log->info('A referral whose two people were merged into one was removed', ['referralId' => $kept->public_id]);
            $kept = null;
        }
        if ($theirs === null) {
            return;
        }
        if ($theirs->referrer_person_id === $to && ! $theirs->isSettled()) {
            $theirs->delete();
            $this->log->info('A referral whose two people were merged into one was removed', ['referralId' => $theirs->public_id]);

            return;
        }
        if ($kept !== null) {
            $keepTheirs = $theirs->isSettled() && ! $kept->isSettled() || ($theirs->isSettled() === $kept->isSettled() && $theirs->id < $kept->id);
            $removed = $keepTheirs ? $kept : $theirs;
            $removed->delete();
            $this->log->info('One of two referrals of people merged into one was removed', ['referralId' => $removed->public_id]);
            if (! $keepTheirs) {
                return;
            }
        }
        $theirs->referred_person_id = $to;
        $theirs->save();
    }

    /**
     * Keep the kept person's own code, or move the merged person's to them where they had none; the other is
     * removed.
     *
     * @param  int  $from  The merged person's row key.
     * @param  int  $to  The kept person's row key.
     */
    private function moveCode(int $from, int $to): void
    {
        $theirs = ReferralCode::query()->where('person_id', $from)->first();
        if ($theirs === null) {
            return;
        }
        if (ReferralCode::query()->where('person_id', $to)->exists()) {
            $theirs->delete();

            return;
        }
        $theirs->person_id = $to;
        $theirs->save();
    }
}
