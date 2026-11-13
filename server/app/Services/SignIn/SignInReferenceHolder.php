<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\SignIn\SignInSession;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The sign-in part's references to people, for a merge (docs/design.md MEM-14): the sign-in sessions
 * and personal tokens. The sessions of the sign-in that is not kept are ended, so the discarded record's
 * browsers and tokens never open the kept one; then every session of the person merged is moved to the
 * person kept, ended or not, through the audit path, so no row refers to the merged person.
 */
final readonly class SignInReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  SignInSessions  $sessions  Ends the sessions of the sign-in not kept.
     */
    public function __construct(private SignInSessions $sessions) {}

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
     * End the sessions of the sign-in not kept, then move the merged person's to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        if ($merge->keepSignInOf !== null) {
            $this->sessions->endEverySessionOf($merge->keepsSignInOfMerged() ? $merge->to : $merge->from, SignInSessionEnd::MergedAway);
        }
        foreach (SignInSession::query()->where('person_id', $merge->from->id)->orderBy('id')->lockForUpdate()->get() as $session) {
            $session->person_id = $merge->to->id;
            $session->save();
        }
    }
}
