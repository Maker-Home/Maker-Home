<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Contracts\People\SignInAddresses;
use App\Contracts\SignIn\FreshProofs;
use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\LinkKind;
use App\Enums\SignInPages\PasswordCheck;
use App\Http\Requests\SignInPages\PressRequest;
use App\Http\Requests\SignInPages\ProofPasswordRequest;
use App\Models\People\Person;
use App\Models\SignIn\FreshProof;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Services\SignInPages\FreshProofWords;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\PasswordProofs;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignInLinks;
use App\Services\SignInPages\SignIns;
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
 * client gave, with its state, under a new browser session id and forgery secret. Only the browser
 * signed in to the session that asked can give it (R91). A browser that is not signed in to that session
 * while the proof still waits is sent back to the client with the state and `error=signInNeeded`, and no
 * proof is given: the client ends its sign-in, signs the person in again and asks again. A right
 * password shorter than the account now asks proves nothing: the page says so and offers the reset link.
 * A proof that has been given or has run out, or whose session has ended, is answered with one page that
 * says it does not work.
 */
final readonly class FreshProofPage extends SignInPageController
{
    /** The error a browser not signed in to the proof's session is sent back to the client with. */
    public const string SIGN_IN_NEEDED = 'signInNeeded';

    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  ConnectionInterface  $database  The transaction a link's proof is given in.
     * @param  FreshProofs  $proofs  Finds and gives the proof.
     * @param  FreshProofWords  $words  What it is for.
     * @param  SignInAccounts  $accounts  The person who proves.
     * @param  PasswordProofs  $passwords  Checks the password, counting and slowing guesses.
     * @param  SignInAddresses  $signInAddresses  What wrong passwords count against.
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
        private PasswordProofs $passwords,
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
            return $this->notGiven($proofId);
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
            return $this->notGiven($proofId);
        }
        $this->signIns->knowAsSignedIn($form, $person);
        $checked = $this->passwords->check($form, $person, $this->countedAs($person), $form->password());
        if ($checked === PasswordCheck::Held) {
            return $this->backTo(SignInPagesAddresses::FRESH_PROOF.$proof->public_id, ['password' => $this->passwords->heldWords($form, $this->countedAs($person))]);
        }
        if ($checked === PasswordCheck::Wrong) {
            return $this->backTo(SignInPagesAddresses::FRESH_PROOF.$proof->public_id, ['password' => 'That is not your password.']);
        }
        if ($checked === PasswordCheck::TooShort) {
            return $this->tooShort(SignInPagesAddresses::FRESH_PROOF.$proof->public_id, 'password');
        }
        $step = $this->secondFactor->forProof($proof);
        if ($step !== null) {
            return $this->onTo($step);
        }

        $given = $this->proofs->give($proof, $browser, SignInFactor::Password);

        return $this->onTo($given instanceof Refusal ? SignInPagesAddresses::LINK_NOT_WORKING : $this->givenIn($form, $given));
    }

    /**
     * Send a new emailed link that gives the proof; a person who has a second factor goes on to the step
     * instead, and is sent no link, since a link never proves them.
     *
     * @param  PressRequest  $form  The press.
     * @param  string  $proofId  The proof's id.
     */
    public function link(PressRequest $form, string $proofId): RedirectResponse
    {
        [$proof, $person] = $this->awaiting($proofId);
        if ($proof === null || $person === null) {
            return $this->notGiven($proofId);
        }
        $step = $this->secondFactor->forProof($proof);
        if ($step !== null) {
            return $this->onTo($step);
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
        if ($proof === null || $link === null || $browser === null) {
            return $this->onTo($this->again($form) ?? SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $step = $this->secondFactor->forProof($proof);
        if ($step !== null) {
            return $this->onTo($step);
        }
        $session = $form->session();
        $given = $this->database->transaction(fn (): FreshProof|Refusal|null => $this->links->claim($link, $session) ? $this->proofs->give($proof, $browser, SignInFactor::EmailedLink) : null);
        OpenedLink::forget($session);

        return $this->onTo($given instanceof FreshProof ? $this->givenIn($form, $given) : $this->again($form) ?? SignInPagesAddresses::LINK_NOT_WORKING);
    }

    /**
     * Where a second press of a proof's link this browser pressed moments ago goes, after the first or
     * crossing it: back to the client, as the first went, giving nothing again; null when there was no
     * such press (R96).
     *
     * @param  PressRequest  $form  The press.
     */
    private function again(PressRequest $form): ?string
    {
        $link = $this->links->recentPress($form->session(), LinkKind::FreshProof);
        $proof = $link === null ? null : $this->links->givenProofOf($link);

        return $proof === null ? null : $this->returnAddress($proof);
    }

    /**
     * The answer to a page whose proof the browser cannot give: back to the client with
     * `error=signInNeeded` while the proof still waits on another session than the browser's, so the
     * person signs in again there; otherwise the page that says the link does not work.
     *
     * @param  string  $proofId  The proof's id, from the address.
     */
    private function notGiven(string $proofId): RedirectResponse
    {
        $proof = $this->proofs->waiting($proofId);
        $browser = $this->signIns->current();
        if ($proof === null || $proof->sign_in_session_id === $browser?->id) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->onTo($this->returnAddress($proof, ['error' => self::SIGN_IN_NEEDED]));
    }

    /**
     * The client's address once a proof is given, the browser's session given a new id and a new
     * forgery secret first, as at a sign-in (SEC-19).
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  FreshProof  $proof  The proof given.
     */
    private function givenIn(Request $request, FreshProof $proof): string
    {
        $request->session()->migrate(true);
        $request->session()->regenerateToken();

        return $this->returnAddress($proof);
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
     * @param  FreshProof  $proof  The proof.
     * @param  array<string, string>  $more  What else the address carries, such as an error.
     */
    private function returnAddress(FreshProof $proof, array $more = []): string
    {
        $address = $proof->return_address;

        return $address.(str_contains($address, '?') ? '&' : '?').http_build_query(['state' => $proof->state, ...$more]);
    }
}
