<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\People\Person;
use App\Models\SecondFactor\Authenticator;
use App\Models\SecondFactor\Passkey;
use App\Models\SecondFactor\RecoveryCode;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The second factor part's references to people, for a merge (docs/design.md MEM-14, SEC-2): authenticator
 * apps, passkeys and security keys, and recovery codes, which belong to a sign-in. The factors and codes
 * of the sign-in the merge keeps go to the person kept, and the other sign-in's are removed; a merge that
 * keeps no sign-in keeps none of either. So the kept sign-in ends with exactly the second factor it had,
 * never none where it had one and never the discarded record's. Every move and removal goes through the
 * audit path, inside the merge's transaction, under each person's own lock for a change of factors.
 */
final readonly class SecondFactorReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  SecondFactorService  $factors  Removes a passkey through the library and takes each lock.
     */
    public function __construct(private SecondFactorService $factors) {}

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
     * Keep the factors of the sign-in kept, on the person kept, and remove the other's.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->factors->lockForMerge($merge->to, $merge->from);
        if ($merge->keepsSignInOfMerged()) {
            $this->remove($merge->to);
            $this->move($merge->from, $merge->to);

            return;
        }
        $this->remove($merge->from);
        if ($merge->keepSignInOf === null) {
            $this->remove($merge->to);
        }
    }

    /**
     * Move every factor and recovery code of one person to another.
     *
     * @param  Person  $from  Whose they were.
     * @param  Person  $to  Whose they become.
     */
    private function move(Person $from, Person $to): void
    {
        foreach (Authenticator::query()->where('person_id', $from->id)->orderBy('id')->lockForUpdate()->get() as $authenticator) {
            $authenticator->person_id = $to->id;
            $authenticator->save();
        }
        foreach (Passkey::query()->where('person_id', $from->id)->orderBy('id')->lockForUpdate()->get() as $passkey) {
            $passkey->person_id = $to->id;
            $passkey->save();
        }
        foreach (RecoveryCode::query()->where('person_id', $from->id)->orderBy('id')->lockForUpdate()->get() as $code) {
            $code->person_id = $to->id;
            $code->save();
        }
    }

    /**
     * Remove every factor and recovery code of a person.
     *
     * @param  Person  $person  The person.
     */
    private function remove(Person $person): void
    {
        foreach (Authenticator::query()->where('person_id', $person->id)->orderBy('id')->lockForUpdate()->get() as $authenticator) {
            $authenticator->delete();
        }
        foreach (Passkey::query()->where('person_id', $person->id)->orderBy('id')->lockForUpdate()->get() as $passkey) {
            $this->factors->deletePasskeyOf($person, $passkey);
        }
        foreach (RecoveryCode::query()->where('person_id', $person->id)->orderBy('id')->lockForUpdate()->get() as $code) {
            $code->delete();
        }
    }
}
