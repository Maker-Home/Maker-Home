<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Services\Ledger\Ledger;
use App\Services\Permissions\RoleGrantReader;
use App\Support\Api\Caller;
use App\Support\People\PersonMerge;
use App\Support\People\PersonReferenceHolders;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Merging two people (docs/design.md MEM-14): the one place it is done, in one transaction.
 *
 * A merge moves the merged record's roles and certifications to the record kept, so a caller who is one
 * of the two records merges their own record only where the other record holds no permission they lack
 * (PRM-7): otherwise they are refused before anything is read, and so is an integration key whose maker is
 * one of the two, read where the maker was merged into another record, since a key acts within its maker's
 * authority. A holder of the global admin permission lacks none. It takes both people's ledger locks
 * first, the ledger's one order ({@see Ledger}), so a write of either one's money under way finishes first
 * and one that starts meanwhile waits and finds its payer merged; then it locks both people's rows, in
 * row-key order so two merges cannot wait on each other, reads again that both still stand, and reads both rows again under the lock, so what the holders compare
 * and fill is what is stored. Every part's holder is asked first whether it can take the merge, so a
 * refusal leaves nothing written; each is told whose sign-in is kept ({@see PersonMerge}). The sign-in
 * not kept loses its mark before anything moves, so the kept person never has two, and the change is
 * written as a sign-in address change of the kept person holding the released address, where no later
 * edit of a contact point reaches it, so that address can be told. Then each holder moves its
 * references, the merged person names the one kept, and `person.merged` is announced naming that
 * change, if there was one, and the kept record's fields the merge filled ({@see PeopleAnnouncements}).
 */
final readonly class PersonMergeService implements PersonMerger
{
    /**
     * @param  ConnectionResolverInterface  $connections  The merge's transaction. Its default connection is asked at each call.
     * @param  PersonReferenceHolders  $holders  Every part's references to people.
     * @param  SignInAddressRepository  $signIns  Each person's sign-in address.
     * @param  PeopleAnnouncements  $hooks  Announces the merge.
     * @param  ActedByCaller  $actors  Who the caller acts as: its person, or an integration key.
     * @param  ResponsiblePerson  $responsible  The maker of an integration key that calls.
     * @param  KeyColumns  $keyColumns  Whether the records a merge changes keep a key yet.
     * @param  Ledger  $ledger  Both people's ledger locks, taken before their rows.
     * @param  RoleGrantReader  $grants  What each of the two records holds, for a merge of the caller's own.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PersonReferenceHolders $holders,
        private SignInAddressRepository $signIns,
        private PeopleAnnouncements $hooks,
        private ActedByCaller $actors,
        private ResponsiblePerson $responsible,
        private KeyColumns $keyColumns,
        private Ledger $ledger,
        private RoleGrantReader $grants,
    ) {}

    /**
     * Merge one person into another.
     *
     * @param  Person  $kept  The record kept.
     * @param  Person  $merged  The record merged into it.
     * @param  ?Person  $keepSignInOf  Whose sign-in is kept.
     * @param  ?Caller  $by  Who asks for the merge.
     */
    #[\Override]
    public function merge(Person $kept, Person $merged, ?Person $keepSignInOf = null, ?Caller $by = null): Person|Refusal
    {
        if ($kept->id === $merged->id) {
            return new Refusal(RefusalCode::SameRecord, 'A record is not merged into itself.', 'The two records named are one record.');
        }
        if ($by?->personId !== null) {
            $self = match ($by->personId->value) {
                $kept->public_id => $kept,
                $merged->public_id => $merged,
                default => null,
            };
            if ($self !== null && ($refusal = $this->own($self, $self->id === $kept->id ? $merged : $kept)) !== null) {
                return $refusal;
            }
        }
        $actedBy = $by === null ? null : $this->actors->of($by);
        // A key acts within its maker's authority, so it merges neither its maker's own record, nor the record
        // its maker was merged into (MEM-14, API-22).
        if ($actedBy !== null && $actedBy->isKey()) {
            $maker = $this->responsible->of($actedBy);
            if ($maker !== null && in_array($maker->id, [$kept->id, $merged->id], true) && ($refusal = $this->own($maker, $maker->id === $kept->id ? $merged : $kept)) !== null) {
                return $refusal;
            }
            $pending = $this->keyColumns->refusal($actedBy, 'merge records', ['certification_holdings.revoked_by_integration_key_id']);
            if ($pending !== null) {
                return $pending;
            }
        }

        return $this->connections->connection()->transaction(function () use ($kept, $merged, $keepSignInOf, $by, $actedBy): Person|Refusal {
            $this->ledger->lockLedgersOf([], [$kept->id, $merged->id]);
            $standing = Person::query()->whereKey([$kept->id, $merged->id])->whereNull('merged_into_person_id')
                ->orderBy('id')->lockForUpdate()->pluck('id')->all();
            if (count($standing) !== 2) {
                return $this->unknown('One of the two records was merged already.');
            }
            $kept->refresh();
            $merged->refresh();
            $keptSignIn = $this->signIns->findForPerson($kept);
            $mergedSignIn = $this->signIns->findForPerson($merged);
            if ($keptSignIn !== null || $mergedSignIn !== null) {
                if ($keepSignInOf === null) {
                    return new Refusal(RefusalCode::SignInOnRecord, 'One of the two records has a sign-in, so choose whose is kept.', 'A merge where either record has a sign-in keeps exactly one, which is named.');
                }
                $chosen = match ($keepSignInOf->id) {
                    $kept->id => $keptSignIn,
                    $merged->id => $mergedSignIn,
                    default => null,
                };
                if ($chosen === null) {
                    return $this->unknown('The sign-in kept is one of the two records\' own.');
                }
            } elseif ($keepSignInOf !== null && ! in_array($keepSignInOf->id, [$kept->id, $merged->id], true)) {
                return $this->unknown('The sign-in kept is one of the two records\' own.');
            }
            $merge = new PersonMerge($merged, $kept, $keepSignInOf, $by, $actedBy);
            foreach ($this->holders->all() as $holder) {
                $refusal = $holder->checkMerge($merge);
                if ($refusal !== null) {
                    return $refusal;
                }
            }

            $released = null;
            if ($keptSignIn !== null && $mergedSignIn !== null) {
                [$lost, $chosen] = $keepSignInOf->id === $kept->id ? [$mergedSignIn, $keptSignIn] : [$keptSignIn, $mergedSignIn];
                $released = $this->signIns->releaseAddressForMerge($lost, $chosen, $kept);
            }
            $keptBefore = $kept->getAttributes();
            $pointsMove = ContactPoint::query()->where('person_id', $merged->id)->exists();
            foreach ($this->holders->all() as $holder) {
                $holder->moveReferences($merge);
            }
            $merged->merged_into_person_id = $kept->id;
            $merged->save();
            $kept->refresh();
            $filled = PeopleAnnouncements::changedFields($keptBefore, $kept->getAttributes());
            $this->hooks->merged($kept, $merged, $pointsMove ? [...$filled, 'contactPoints'] : $filled, $released);

            return $kept;
        });
    }

    /**
     * The refusal of a merge of the caller's own record, or of the record of the maker of the key that
     * calls, with a record that holds a permission the caller's record lacks, which would raise the caller
     * (PRM-7). Null where the other record holds nothing the caller lacks everywhere, a permission held under a
     * limit alone included, or where the caller holds the global admin permission, which lacks none.
     *
     * @param  Person  $self  The caller's own record, one of the two.
     * @param  Person  $other  The other record.
     */
    private function own(Person $self, Person $other): ?Refusal
    {
        $mine = $this->grants->of($self->id);
        if ($mine->isGranted(Permission::SystemGlobalAdmin)) {
            return null;
        }
        $theirs = $this->grants->of($other->id);
        $held = [...array_keys($mine->granted), ...array_keys($mine->certified)];
        foreach ([...array_keys($theirs->granted), ...array_keys($theirs->certified), ...array_keys($theirs->limited)] as $key) {
            if (! in_array($key, $held, true)) {
                return new Refusal(RefusalCode::OwnRecord, 'You cannot merge your own record with one that has permissions you lack. Another admin does.', 'The caller is one of the two records named, or the key that calls was made by one of them, and the other record holds a permission the caller lacks, which nobody gives themselves (PRM-7).');
            }
        }

        return null;
    }

    /**
     * The refusal for a record that cannot be named in a merge.
     *
     * @param  string  $devMessage  What the developer is told.
     */
    private function unknown(string $devMessage): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'One of the records named cannot be merged.', $devMessage);
    }
}
