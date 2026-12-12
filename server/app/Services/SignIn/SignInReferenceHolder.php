<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignIn\SignInSessionType;
use App\Models\SignIn\SignInSession;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The sign-in part's references to people, for a merge (docs/design.md MEM-14): the sign-in sessions
 * and personal tokens. The sessions of the sign-in that is not kept are ended, so the discarded record's
 * browsers and tokens never open the kept one, but for the sessions of single-purpose links, which are the
 * links' own; then every session of the person merged is moved to the person kept, ended or not, through
 * the audit path, so no row refers to the merged person and a link's token goes on working.
 */
final readonly class SignInReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  SignInSessionRepository  $sessions  Ends the sessions of the sign-in not kept.
     */
    public function __construct(private SignInSessionRepository $sessions) {}

    /**
     * Nothing here stands in the way of a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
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
            $notKept = $merge->keepsSignInOfMerged() ? $merge->to : $merge->from;
            // A link's session is the link's and not the sign-in's: it moves with the rest, so a token in hand goes on working.
            $ending = SignInSession::query()->where('person_id', $notKept->id)->whereNull('ended_at')
                ->where('type', '<>', SignInSessionType::Link->value)->orderBy('id')->get();
            foreach ($ending as $session) {
                $this->sessions->end($session, SignInSessionEnd::MergedAway);
            }
        }
        foreach (SignInSession::query()->where('person_id', $merge->from->id)->orderBy('id')->lockForUpdate()->get() as $session) {
            $session->person_id = $merge->to->id;
            $session->save();
        }
    }
}
