<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\Notifications\DoNotSend;
use App\Contracts\People\SignInAddresses;
use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Enums\SignInPages\LinkKind;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Models\SignIn\FreshProof;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Support\PublicId;
use App\Support\SignInPages\IssuedLink;
use App\Support\SignInPages\OpenedLink;
use App\Support\SignInPages\SignInPagesAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * The links of the sign-in pages (docs/design.md SEC-20, SEC-32, MEM-21, SEC-59, OPS-31): the one place
 * a link is made, found and used.
 *
 * A link's secret is 256 random bits from the system's random source, written in base64url; the record
 * keeps only its SHA-256, and the secret is handed back once, in the link's address. A link works once:
 * using it is a claim on its record, taken under a row lock, so two presses of one link use it once. It
 * works until the end its kind's setting gave it when it was made. Making a new link changes no other:
 * asking again never cancels a link that has not run out, so a person who knows only someone's address
 * cannot keep them from signing in.
 *
 * Using a link that was sent to an address takes that address off the do-not-send list, in the same
 * transaction (MSG-6, R79): the address has shown that it receives and that its owner wants the mail. A
 * confirming link was sent to the new address it confirms; a sign-in, reset or proof link to the
 * person's sign-in address. A set-up link is printed for an admin and sent to no address.
 */
final readonly class SignInLinks
{
    /** How many random bytes a secret has. */
    private const int SECRET_BYTES = 32;

    /**
     * @param  ConnectionInterface  $database  The transaction each change runs in.
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  How long each kind lives.
     * @param  RandomSource  $random  The secrets.
     * @param  SignInPagesAddresses  $addresses  The link's address.
     * @param  DoNotSend  $doNotSend  The list a used link's address leaves.
     * @param  SignInAddresses  $signInAddresses  The address a link of most kinds was sent to.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private RandomSource $random,
        private SignInPagesAddresses $addresses,
        private DoNotSend $doNotSend,
        private SignInAddresses $signInAddresses,
    ) {}

    /**
     * Make a link for a person.
     *
     * @param  Person  $person  Whom it signs in, proves or asks to confirm.
     * @param  LinkKind  $kind  What it does.
     * @param  ?FreshProof  $proof  The proof a fresh proof's link gives.
     * @param  ?string  $newAddress  The address a confirming link confirms.
     * @param  ?SignInAddressCheck  $check  The ID check of a change made for another person.
     * @param  ?SignInSession  $session  The sign-in session a person asked for their own change in.
     *
     * @throws \InvalidArgumentException When what the kind needs is missing, or given to a kind that needs none.
     */
    public function issue(Person $person, LinkKind $kind, ?FreshProof $proof = null, ?string $newAddress = null, ?SignInAddressCheck $check = null, ?SignInSession $session = null): IssuedLink
    {
        if (($kind === LinkKind::FreshProof) !== ($proof !== null)) {
            throw new \InvalidArgumentException('A fresh proof\'s link names its proof, and only that kind does.');
        }
        if (($kind === LinkKind::SignInAddress) !== ($newAddress !== null) || ($kind !== LinkKind::SignInAddress && ($check !== null || $session !== null))) {
            throw new \InvalidArgumentException('A confirming link names the new address, and only that kind names an ID check or a session.');
        }
        $secret = rtrim(strtr(base64_encode($this->random->bytes(self::SECRET_BYTES)), '+/', '-_'), '=');

        return $this->database->transaction(function () use ($person, $kind, $proof, $newAddress, $check, $session, $secret): IssuedLink {
            $link = new SignInLink([
                'person_id' => $person->id,
                'kind' => $kind,
                'fingerprint' => self::fingerprint($secret),
                'expires_at' => $this->now()->addSeconds($this->settings->integer($kind->lifetimeSetting())),
                'used_at' => null,
                'fresh_proof_id' => $proof?->id,
                'sign_in_address_check_id' => $check?->id,
                'sign_in_session_id' => $session?->id,
                'new_address' => $newAddress,
            ]);
            $link->save();

            return new IssuedLink($link, $this->addresses->link($secret));
        });
    }

    /**
     * The link a secret opens, while it can still be used: not used, not run out. Null for a secret of
     * the wrong shape or one never given.
     *
     * @param  string  $secret  The secret, as the link's address carried it.
     */
    public function opened(#[\SensitiveParameter] string $secret): ?SignInLink
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $secret) !== 1) {
            return null;
        }
        $link = SignInLink::query()->where('fingerprint', self::fingerprint($secret))->first();

        return $link !== null && $this->isUsable($link) ? $link : null;
    }

    /**
     * A link by its public id, while it can still be used; null otherwise.
     *
     * @param  string  $publicId  The id, as the browser's session kept it.
     */
    public function usable(string $publicId): ?SignInLink
    {
        if (! PublicId::fromText($publicId) instanceof PublicId) {
            return null;
        }
        $link = SignInLink::query()->where('public_id', $publicId)->first();

        return $link !== null && $this->isUsable($link) ? $link : null;
    }

    /**
     * The link a browser opened, kept in its session, while it can still be used and is of one of the
     * kinds a page takes; null otherwise.
     *
     * @param  Session  $session  The browser's session on the sign-in pages.
     * @param  LinkKind  ...$kinds  The kinds the page takes.
     */
    public function openedIn(Session $session, LinkKind ...$kinds): ?SignInLink
    {
        $linkId = OpenedLink::of($session);
        $link = $linkId === null ? null : $this->usable($linkId);

        return $link !== null && in_array($link->kind, $kinds, true) ? $link : null;
    }

    /**
     * The public id of the fresh proof a link gives; null for a link of another kind.
     *
     * @param  SignInLink  $link  The link.
     */
    public function proofIdOf(SignInLink $link): ?string
    {
        if ($link->fresh_proof_id === null) {
            return null;
        }
        $publicId = FreshProof::query()->whereKey($link->fresh_proof_id)->value('public_id');

        return is_string($publicId) ? $publicId : null;
    }

    /**
     * Use a link up, now, in one transaction joined to the caller's, and take the address it was sent
     * to off the do-not-send list.
     *
     * @param  SignInLink  $link  The link.
     * @return bool False when it was used already, or has run out, so nothing it does may be done.
     */
    public function claim(SignInLink $link): bool
    {
        return $this->database->transaction(function () use ($link): bool {
            $stored = SignInLink::query()->whereKey($link->id)->lockForUpdate()->first();
            if ($stored === null || ! $this->isUsable($stored)) {
                return false;
            }
            $stored->used_at = $this->now();
            $stored->save();
            $link->setRawAttributes($stored->getAttributes(), true);
            $sentTo = $this->sentTo($stored);
            if ($sentTo !== null) {
                $this->doNotSend->liftForUsedLink($sentTo);
            }

            return true;
        });
    }

    /**
     * The address a link was sent to; null for a set-up link, which is sent to none.
     *
     * @param  SignInLink  $link  The link.
     */
    private function sentTo(SignInLink $link): ?string
    {
        if ($link->kind === LinkKind::SetUp) {
            return null;
        }
        if ($link->kind === LinkKind::SignInAddress) {
            return $link->new_address;
        }
        $person = Person::query()->whereKey($link->person_id)->first();

        return $person === null ? null : $this->signInAddresses->of($person)?->value;
    }

    /**
     * The fingerprint a secret is kept by.
     *
     * @param  string  $secret  The secret.
     */
    public static function fingerprint(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * Whether a link has not been used and has not run out.
     *
     * @param  SignInLink  $link  The link.
     */
    private function isUsable(SignInLink $link): bool
    {
        return $link->used_at === null && $link->expires_at->greaterThan($this->now());
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
