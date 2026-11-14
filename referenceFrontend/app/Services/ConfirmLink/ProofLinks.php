<?php

declare(strict_types=1);

namespace App\Services\ConfirmLink;

use App\Support\ConfirmLink\LinkLanding;
use App\Support\ConfirmLink\LinkWaitingForm;
use Illuminate\Contracts\Session\Session;

/**
 * What the browser's session keeps between the three pages of a fresh proof given by an emailed link
 * (docs/design.md SEC-59): the kept forms a link was sent for, by the proof the link gives, so the page
 * the link opens can send the press to the form's own address; and the last link that landed, so the
 * page the browser is sent on to, whose address holds no secret, knows what it found. Neither holds a
 * secret: a link's secret is passed on to the API once, in the body of a call, and kept nowhere here,
 * and the fields of a kept form stay where the dialog keeps them.
 *
 * A few forms wait at most, the oldest forgotten first, so asking for links again and again cannot fill
 * the session store; a newer landing replaces the one before it. A form whose proof has run out is
 * refused when its state is sent, by the dialog's middleware, so nothing here needs to run out.
 */
final readonly class ProofLinks
{
    /** The session key the forms that wait for a link are kept under, by the proof's id. */
    public const string WAITING_KEY = 'confirmLink.waiting';

    /** The session key of the last link that landed. */
    public const string LANDING_KEY = 'confirmLink.landing';

    /** How many forms may wait for a link at once. */
    public const int MOST_WAITING = 5;

    /**
     * @param  Session  $session  The browser's session.
     */
    public function __construct(private Session $session) {}

    /**
     * Keep a form that a link was sent for, in place of any that waited for the same proof.
     *
     * @param  LinkWaitingForm  $form  The form.
     */
    public function keepWaiting(LinkWaitingForm $form): void
    {
        $waiting = $this->stored(self::WAITING_KEY);
        unset($waiting[$form->freshProofId]);
        $waiting[$form->freshProofId] = $form->toArray();
        $this->session->put(self::WAITING_KEY, array_slice($waiting, -self::MOST_WAITING, null, true));
    }

    /**
     * The form that waits for a proof, for the person signed in now.
     *
     * @param  string  $freshProofId  The proof.
     * @param  ?string  $personId  Who is signed in now; null when that is not known, and then nothing is.
     * @return ?LinkWaitingForm Null when no form of theirs waits for it.
     */
    public function waitingFor(string $freshProofId, ?string $personId): ?LinkWaitingForm
    {
        $stored = $this->stored(self::WAITING_KEY)[$freshProofId] ?? null;
        $form = is_array($stored) ? LinkWaitingForm::fromStored($stored) : null;

        return $form !== null && $personId !== null && $form->personId === $personId ? $form : null;
    }

    /**
     * Keep what a link's landing found, in place of the last one.
     *
     * @param  LinkLanding  $landing  What it found.
     */
    public function keepLanding(LinkLanding $landing): void
    {
        $this->session->put(self::LANDING_KEY, $landing->toArray());
    }

    /**
     * What the last link's landing found.
     *
     * @return ?LinkLanding Null when no link landed in this browser's session.
     */
    public function landing(): ?LinkLanding
    {
        $stored = $this->session->get(self::LANDING_KEY);

        return is_array($stored) ? LinkLanding::fromStored($stored) : null;
    }

    /**
     * What is kept under a session key.
     *
     * @param  string  $key  The session key.
     * @return array<string, mixed>
     */
    private function stored(string $key): array
    {
        $stored = $this->session->get($key);
        if (! is_array($stored)) {
            return [];
        }
        $kept = [];
        foreach ($stored as $name => $entry) {
            $kept[(string) $name] = $entry;
        }

        return $kept;
    }
}
