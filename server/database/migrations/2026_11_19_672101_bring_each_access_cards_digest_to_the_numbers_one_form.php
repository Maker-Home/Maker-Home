<?php

/*
 * An access card's number is matched whatever zeros lead it and whatever case its letters have
 * (docs/design.md ACC-4, ACC-6): its digest is made of the number's one form, its leading zeros dropped and
 * its letters read as capitals. The cards assigned before were digested as their numbers were typed, so
 * each card's digest is made again from its number, read back from the encrypted column, which stays as
 * it was typed. Nothing else of a card changes, when it was last changed included, and a card whose digest
 * is right already is not written. Unassigned cards are brought to the form too, so a check of a moment
 * when one was still assigned finds it.
 *
 * Two cards assigned now whose numbers become one are never merged, and neither is dropped: they are
 * found before anything is written, and where there are any it stops, changes nothing, and says how many
 * cards they are, never a number or whose, and names `mh access card-clashes`, which lists them in pairs
 * by their ids. One of each pair must be unassigned or replaced by hand before the upgrade is run again. It holds the lock every assignment takes, so no card is assigned while it works, and it
 * runs in the upgrade's one transaction, so stopped part way it leaves nothing; run again, it writes
 * nothing more. Each write goes through the cards' audit path as the system's doing, and the trail records
 * that the digest changed and never its value. A fresh install has no card.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\AccessCards\AccessCard;
use App\Services\AccessCards\AccessCardNumbers;
use App\Services\AccessCards\AccessCards;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:accessCardNumberForm';

    /** How long it waits for an assignment under way, in seconds. */
    private const float LOCK_WAIT_SECONDS = 30.0;

    /**
     * Stop where two cards assigned now become one number; otherwise make each card's digest again.
     *
     * @throws RuntimeException When an assignment holds the lock past the wait, or two cards assigned now
     *                          become one number.
     */
    public function up(): void
    {
        if (! app(NamedLock::class)->acquireForTransaction(AccessCards::LOCK, self::LOCK_WAIT_SECONDS)) {
            throw new RuntimeException('An access card is still being assigned. Nothing was changed. Run the upgrade again.');
        }
        $numbers = app(AccessCardNumbers::class);
        /** @var array<int, string> $changed Each card whose digest changes, by its row key, to its new digest. */
        $changed = [];
        /** @var array<string, int> $assigned How many cards assigned now each new digest is. */
        $assigned = [];
        foreach ((new AccessCard)->newQuery()->orderBy('id')->lazyById() as $card) {
            $digest = $numbers->digest($numbers->numberOf($card));
            if ($card->unassigned_at === null) {
                $assigned[$digest] = ($assigned[$digest] ?? 0) + 1;
            }
            if (! hash_equals($card->number_digest, $digest)) {
                $changed[$card->id] = $digest;
            }
        }
        $clashing = array_sum(array_filter($assigned, static fn (int $count): bool => $count > 1));
        if ($clashing > 0) {
            throw new RuntimeException("{$clashing} access cards assigned now have the same number as another once leading zeros and the case of letters are ignored. Nothing was changed. List them in pairs with mh access card-clashes, unassign or replace one card of each pair by hand, then run the upgrade again.");
        }
        if ($changed === []) {
            return;
        }

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function () use ($changed): void {
            foreach ((new AccessCard)->newQuery()->whereKey(array_keys($changed))->orderBy('id')->get() as $card) {
                $card->number_digest = $changed[$card->id];
                $card->timestamps = false;
                $card->save();
            }
        });
    }
};
