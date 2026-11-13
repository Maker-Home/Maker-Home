<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Contracts\People\SignInAddresses;
use App\Contracts\SignIn\FreshProofs;
use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\LinkKind;
use App\Http\Requests\SignInPages\PressRequest;
use App\Http\Requests\SignInPages\ProofPasswordRequest;
use App\Models\People\Person;
use App\Models\SignIn\FreshProof;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Services\SignInPages\FreshProofWords;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignInLinks;
use App\Services\SignInPages\SignIns;
use App\Services\SignInPages\WrongPasswords;
use App\Support\Refusal;
use App\Support\SignInPages\OpenedLink;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The page where a fresh proof is given (docs/design.md SEC-59, API-13, R37): the address the operation
 * `requestFreshProof` sends a person to.
 *
 * It says in the server's own words what is about to be done, and the records it is for. The person of
 * the sign-in session that asked proves again: with their password, or with a new emailed link, sent to
 * their sign-in address and opened on the page it leads to; a person who has a second factor is sent to
 * the step after the first factor instead, which alone can record their proof. The proof is recorded for
 * that operation and those records, on that session, and the browser goes back to the address the
 * client gave, with its state. Only the browser signed in to the session that asked can give it. A
 * proof that has been given, has run out, whose session has ended or that another browser opens is
 * answered with one page that says it does not work.
 */
final readonly class FreshProofPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  ConnectionInterface  $database  The transaction a link's proof is given in.
     * @param  FreshProofs  $proofs  Finds and gives the proof.
     * @param  FreshProofWords  $words  What it is for.
     * @param  SignInAccounts  $accounts  The person who proves.
     * @param  Passwords  $passwords  Checks the password.
     * @param  WrongPasswords  $wrongPasswords  Slows down guessing.
     * @param  SignInAddresses  $signInAddresses  Where a link goes, and what wrong passwords count against.
     * @param  SecondFactorStep  $secondFactor  The step for a person who has a second factor.
     * @param  LinkMessages  $messages  Sends the link.
     * @param  SignInLinks  $links  The link the browser opened.
     * @param  SignIns  $signIns  The session the browser is signed in to.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private ConnectionInterface $database,
        private FreshProofs $proofs,
        private FreshProofWords $words,
        private SignInAccounts $accounts,
        private Passwords $passwords,
        private WrongPasswords $wrongPasswords,
        private SignInAddresses $signInAddresses,
        private SecondFactorStep $secondFactor,
        private LinkMessages $messages,
        private SignInLinks $links,
        private SignIns $signIns,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page; a person who has a second factor goes on to the step after the first factor, where they
     * give it, since nothing else proves them.
     *
     * @param  string  $proofId  The proof's id, from the address.
     */
    public function show(string $proofId): Response|RedirectResponse
    {
        [$proof, $person] = $this->awaiting($proofId);
        if ($proof === null || $person === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $step = $this->secondFactor->forProof($proof);
        if ($step !== null) {
            return $this->onTo($step);
        }

        return $this->page('signIn.freshProof', ['proof' => $proof, 'action' => $this->words->action($proof), 'records' => $this->words->records($proof)]);
    }

    /**
     * Prove with the password.
     *
     * @param  ProofPasswordRequest  $form  The password.
     * @param  string  $proofId  The proof's id.
     */
    public function password(ProofPasswordRequest $form, string $proofId): RedirectResponse
    {
        [$proof, $person, $browser] = $this->awaiting($proofId);
        if ($proof === null || $person === null || $browser === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $counted = $this->countedAs($person);
        $this->wrongPasswords->slowDown($counted);
        if (! $this->passwords->matches($person, $form->password())) {
            $this->wrongPasswords->count($counted);

            return $this->backTo(SignInPagesAddresses::FRESH_PROOF.$proof->public_id, ['password' => 'That is not your password.']);
        }
        $step = $this->secondFactor->forProof($proof);
        if ($step !== null) {
            return $this->onTo($step);
        }

        $given = $this->proofs->give($proof, $browser, SignInFactor::Password);

        return $this->onTo($given instanceof Refusal ? SignInPagesAddresses::LINK_NOT_WORKING : $this->returnAddress($given));
    }

    /**
     * Send a new emailed link that gives the proof.
     *
     * @param  PressRequest  $form  The press.
     * @param  string  $proofId  The proof's id.
     */
    public function link(PressRequest $form, string $proofId): RedirectResponse
    {
        [$proof, $person] = $this->awaiting($proofId);
        if ($proof === null || $person === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $this->messages->sendFreshProof($person, $proof);
        $form->session()->flash('status', 'A link has been sent to your sign-in address. Open it to go on.');

        return $this->onTo(SignInPagesAddresses::FRESH_PROOF.$proof->public_id);
    }

    /**
     * The page an emailed link for a proof opens.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function linkShow(Request $request): Response|RedirectResponse
    {
        [$proof] = $this->openedProof($request);
        if ($proof === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->page('signIn.freshProofLink', ['action' => $this->words->action($proof), 'records' => $this->words->records($proof)]);
    }

    /**
     * Prove with the emailed link the browser opened, using it up.
     *
     * @param  PressRequest  $form  The press.
     */
    public function linkPress(PressRequest $form): RedirectResponse
    {
        [$proof, $link, $browser] = $this->openedProof($form);
        OpenedLink::forget($form->session());
        if ($proof === null || $link === null || $browser === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $step = $this->secondFactor->forProof($proof);
        if ($step !== null) {
            return $this->onTo($step);
        }
        $given = $this->database->transaction(fn (): FreshProof|Refusal|null => $this->links->claim($link) ? $this->proofs->give($proof, $browser, SignInFactor::EmailedLink) : null);

        return $this->onTo($given instanceof FreshProof ? $this->returnAddress($given) : SignInPagesAddresses::LINK_NOT_WORKING);
    }

    /**
     * A proof waiting to be given by the browser's own sign-in session, with the person who gives it and
     * that session; nulls when any is not there.
     *
     * @param  string  $proofId  The proof's id.
     * @return array{0: ?FreshProof, 1: ?Person, 2: ?SignInSession}
     */
    private function awaiting(string $proofId): array
    {
        $browser = $this->signIns->current();
        $proof = $browser === null ? null : $this->proofs->awaiting($proofId, $browser);
        if ($proof === null) {
            return [null, null, null];
        }

        return [$proof, $this->accounts->ofProof($proof), $browser];
    }

    /**
     * The proof the link the browser opened gives, while both can still be used, with the link.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @return array{0: ?FreshProof, 1: ?SignInLink, 2: ?SignInSession}
     */
    private function openedProof(Request $request): array
    {
        $link = $this->links->openedIn($request->session(), LinkKind::FreshProof);
        $proofId = $link === null ? null : $this->links->proofIdOf($link);
        [$proof, $person, $browser] = $proofId === null ? [null, null, null] : $this->awaiting($proofId);
        if ($link === null || $proof === null || $person === null || $person->id !== $link->person_id) {
            return [null, null, null];
        }

        return [$proof, $link, $browser];
    }

    /**
     * What wrong passwords for this person are counted against: their sign-in address, as on the sign-in
     * page, so guessing is slowed the same wherever it is tried.
     *
     * @param  Person  $person  The person.
     */
    private function countedAs(Person $person): string
    {
        return $this->signInAddresses->of($person)->value ?? $person->public_id;
    }

    /**
     * The address the client gave, with its state.
     *
     * @param  FreshProof  $proof  The proof given.
     */
    private function returnAddress(FreshProof $proof): string
    {
        $address = $proof->return_address;

        return $address.(str_contains($address, '?') ? '&' : '?').http_build_query(['state' => $proof->state]);
    }
}
