<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\Notifications\SuppressionList;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Enums\SignInPages\LinkType;
use App\Enums\SignInPages\SecurityChange;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Support\Database\BulkEnd;
use App\Support\Database\BulkEndResult;
use App\Support\PublicId;
use App\Support\SignInPages\IssuedLink;
use App\Support\SignInPages\LinkPresses;
use App\Support\SignInPages\OpenedLink;
use App\Support\SignInPages\SignInPagesAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;

/**
 * The links of the sign-in pages (docs/design.md SEC-20, SEC-32, MEM-21, SEC-59, OPS-31): the one place
 * a link is made, found and used.
 *
 * A link's secret is 256 random bits from the system's random source, written in base64url; the record
 * keeps only its SHA-256, and the secret is handed back once, in the link's address. A link works once:
 * using it is a claim on its record, taken under a row lock, so two presses of one link use it once. It
 * works until the end its type's setting gave it when it was made. Making a new link changes no other:
 * asking again never cancels a link that has not run out, so a person who knows only someone's address
 * cannot keep them from signing in.
 *
 * A change that ends a person's sessions uses up their unused links of every type in its transaction
 * (R94): a new password, a new sign-in address, an undo of one, a merge; signing everyone out uses up
 * everyone's. A link asked for afterwards works as any other.
 *
 * A press that uses a link records the fingerprint of the browser session it came with, and the sign-in
 * session it started with the address it sent the browser on to. A second press of that link from the same browser, within a few seconds, is found
 * by {@see recentPress()} and answered as the first was, so a double press neither signs the browser out
 * nor does anything twice (R96). From any other browser, or later, a used link does not work.
 *
 * Using a link that was sent to an address takes that address off the do-not-send list, in the same
 * transaction (MSG-6, R79): the address has shown that it receives and that its owner wants the mail. A
 * confirming link was sent to the address it confirms; an undo's link to the address the change replaced; a sign-in, reset or reauthentication link to the
 * person's sign-in address. A set-up link the command line prints is sent to no address, and one sent by
 * email goes to the sign-in address it sets a password for, which the person signs in with from then
 * on, so its use takes nothing off the list; nor does the link of a sign-in with a temporary password,
 * which is sent nowhere.
 */
final readonly class SignInLinks
{
    /** How many random bytes a secret has. */
    private const int SECRET_BYTES = 32;

    /** How long after a press a second press from the same browser is answered as the first, in seconds. */
    public const int SECOND_PRESS_SECONDS = 10;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each change runs in. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  How long each type lives.
     * @param  RandomSource  $random  The secrets.
     * @param  SignInPagesAddresses  $addresses  The link's address.
     * @param  SuppressionList  $doNotSend  The list a used link's address leaves.
     * @param  SignInAddressRepository  $signInAddresses  The address a link of most types was sent to.
     * @param  BulkEnd  $bulkEnd  Uses up everyone's, a link at a time.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private RandomSource $random,
        private SignInPagesAddresses $addresses,
        private SuppressionList $doNotSend,
        private SignInAddressRepository $signInAddresses,
        private BulkEnd $bulkEnd,
    ) {}

    /**
     * Make a link for a person.
     *
     * @param  Person  $person  Whom it signs in, proves or asks to confirm.
     * @param  LinkType  $type  What it does.
     * @param  ?Reauthentication  $reauthentication  The reauthentication a reauthentication's link gives.
     * @param  ?string  $newAddress  The address a confirming link confirms, a sign-in address or one for messages,
     *                               or the sign-in address
     *                               a set-up link is sent to, which its use confirms; null for a set-up link
     *                               that is sent nowhere, such as one the command line prints.
     * @param  ?SignInAddressCheck  $check  The ID check of a change made for another person.
     * @param  ?SignInSession  $session  The sign-in session a person asked for their own change in, or
     *                                   asked a security reauthentication's link in.
     * @param  ?SecurityChange  $securityChange  The change a security reauthentication's link allows.
     * @param  ?SignInAddressChange  $change  The change of a sign-in address an undo's link undoes.
     *
     * @throws \InvalidArgumentException When what the type needs is missing, or given to a type that needs none.
     */
    public function issue(Person $person, LinkType $type, ?Reauthentication $reauthentication = null, ?string $newAddress = null, ?SignInAddressCheck $check = null, ?SignInSession $session = null, ?SecurityChange $securityChange = null, ?SignInAddressChange $change = null): IssuedLink
    {
        if (($type === LinkType::Reauthentication) !== ($reauthentication !== null)) {
            throw new \InvalidArgumentException('A reauthentication\'s link names its reauthentication, and only that type does.');
        }
        $namesAddress = in_array($type, [LinkType::SignInAddress, LinkType::MessageAddress], true);
        if (($namesAddress && $newAddress === null) || (! $namesAddress && $type !== LinkType::SetUp && $newAddress !== null) || ($type !== LinkType::SignInAddress && $check !== null)) {
            throw new \InvalidArgumentException('A confirming link names the address it is for, a set-up link may name the address it is sent to, and only a sign-in address\'s names an ID check.');
        }
        if (($type === LinkType::SecurityReauthentication) !== ($securityChange !== null) || ($type === LinkType::SecurityReauthentication && $session === null)
            || ($session !== null && ! in_array($type, [LinkType::SignInAddress, LinkType::SecurityReauthentication], true))) {
            throw new \InvalidArgumentException('A security reauthentication\'s link names its change and the session that asked; only it and a confirming link name a session.');
        }
        if (($type === LinkType::UndoSignInAddress) !== ($change !== null)) {
            throw new \InvalidArgumentException('An undo\'s link names the change it undoes, and only that type does.');
        }
        $secret = rtrim(strtr(base64_encode($this->random->bytes(self::SECRET_BYTES)), '+/', '-_'), '=');

        return $this->connections->connection()->transaction(function () use ($person, $type, $reauthentication, $newAddress, $check, $session, $securityChange, $change, $secret): IssuedLink {
            $link = new SignInLink([
                'person_id' => $person->id,
                'type' => $type,
                'fingerprint' => self::fingerprint($secret),
                'expires_at' => $this->now()->addSeconds($this->settings->integer($type->lifetimeSetting())),
                'used_at' => null,
                'reauthentication_id' => $reauthentication?->id,
                'sign_in_address_check_id' => $check?->id,
                'sign_in_session_id' => $session?->id,
                'new_address' => $newAddress,
                'security_change' => $securityChange,
                'sign_in_address_change_id' => $change?->id,
                'used_by_browser' => null,
                'started_sign_in_session_id' => null,
                'went_to' => null,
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
     * Whether a person's set-up link is still on its way or can still be used: none was made for them yet,
     * or one is neither used nor run out.
     *
     * @param  Person  $person  The person.
     */
    public function setUpOutstanding(Person $person): bool
    {
        $links = SignInLink::query()->where('person_id', $person->id)->where('type', LinkType::SetUp->value);

        return ! (clone $links)->exists() || $links->whereNull('used_at')->where('expires_at', '>', $this->now())->exists();
    }

    /**
     * The link a browser opened, kept in its session, while it can still be used and is of one of the
     * types a page takes; null otherwise.
     *
     * @param  Session  $session  The browser's session on the sign-in pages.
     * @param  LinkType  ...$types  The types the page takes.
     */
    public function openedIn(Session $session, LinkType ...$types): ?SignInLink
    {
        $linkId = OpenedLink::of($session);
        $link = $linkId === null ? null : $this->usable($linkId);

        return $link !== null && in_array($link->type, $types, true) ? $link : null;
    }

    /**
     * The public id of the reauthentication a link gives; null for a link of another type.
     *
     * @param  SignInLink  $link  The link.
     */
    public function reauthenticationIdOf(SignInLink $link): ?string
    {
        if ($link->reauthentication_id === null) {
            return null;
        }
        $publicId = Reauthentication::query()->whereKey($link->reauthentication_id)->value('public_id');

        return is_string($publicId) ? $publicId : null;
    }

    /**
     * The reauthentication a link gives, once it has been given; null for a link of another type, or one whose
     * reauthentication waits still.
     *
     * @param  SignInLink  $link  The link.
     */
    public function findGrantedReauthentication(SignInLink $link): ?Reauthentication
    {
        $reauthentication = $link->reauthentication_id === null ? null : Reauthentication::query()->whereKey($link->reauthentication_id)->first();

        return $reauthentication?->given_at === null ? null : $reauthentication;
    }

    /**
     * Use a link up, now, in one transaction joined to the caller's, and take the address it was sent
     * to off the do-not-send list.
     *
     * @param  SignInLink  $link  The link.
     * @param  ?Session  $pressedIn  The browser's session of the press that uses it, whose fingerprint the
     *                               link keeps so a second press from it is answered as the first; null
     *                               for a use that no browser made.
     * @return bool False when it was used already, or has run out, so nothing it does may be done.
     */
    public function claim(SignInLink $link, ?Session $pressedIn = null): bool
    {
        return $this->connections->connection()->transaction(function () use ($link, $pressedIn): bool {
            $stored = SignInLink::query()->whereKey($link->id)->lockForUpdate()->first();
            if ($stored === null || ! $this->isUsable($stored)) {
                return false;
            }
            $stored->used_at = $this->now();
            $stored->used_by_browser = $pressedIn === null ? null : LinkPresses::pressedAs($pressedIn);
            $stored->save();
            $link->setRawAttributes($stored->getAttributes(), true);
            $sentTo = $this->sentTo($stored);
            if ($sentTo !== null) {
                $this->doNotSend->clearForUsedLink($sentTo);
            }

            return true;
        });
    }

    /**
     * Note the sign-in session the press that used a link started, and the address the press sent the
     * browser on to, in the press's transaction, so a second press is signed in to that session and
     * sent where the first went (R96).
     *
     * @param  SignInLink  $link  The link, just claimed.
     * @param  SignInSession  $session  The session the press signed the browser in to.
     * @param  string  $wentTo  The path and query the press sent the browser on to.
     */
    public function recordStarted(SignInLink $link, SignInSession $session, string $wentTo): void
    {
        $this->connections->connection()->transaction(function () use ($link, $session, $wentTo): void {
            $stored = SignInLink::query()->whereKey($link->id)->lockForUpdate()->firstOrFail();
            $stored->started_sign_in_session_id = $session->id;
            $stored->went_to = $wentTo;
            $stored->save();
            $link->setRawAttributes($stored->getAttributes(), true);
        });
    }

    /**
     * End the note that answers a second press of a link as its first (R96): the sign-in session the press
     * started and where it went are forgotten, so no later press is signed in by it. A press that carried
     * another answer than the first ends it.
     *
     * @param  SignInLink  $link  The link a press used.
     */
    public function endPressNote(SignInLink $link): void
    {
        $this->connections->connection()->transaction(function () use ($link): void {
            $stored = SignInLink::query()->whereKey($link->id)->lockForUpdate()->firstOrFail();
            $stored->started_sign_in_session_id = null;
            $stored->went_to = null;
            $stored->save();
            $link->setRawAttributes($stored->getAttributes(), true);
        });
    }

    /**
     * The link of one of a page's types that this browser pressed within the last few seconds, whose
     * second press is answered as the first was; null when there is none (R96).
     *
     * @param  Session  $session  The browser's session on the sign-in pages.
     * @param  LinkType  ...$types  The types the page takes.
     */
    public function recentPress(Session $session, LinkType ...$types): ?SignInLink
    {
        $link = SignInLink::query()->whereIn('used_by_browser', LinkPresses::knownAs($session))
            ->where('used_at', '>=', $this->now()->subSeconds(self::SECOND_PRESS_SECONDS))
            ->orderByDesc('used_at')->orderByDesc('id')->first();

        if ($link === null || ! in_array($link->type, $types, true)) {
            return null;
        }
        LinkPresses::keep($session, (string) $link->used_by_browser);

        return $link;
    }

    /**
     * Use up every unused link of a person, in one transaction joined to the caller's: a change that ends
     * their sessions makes every link sent before it stop working (R94), but for the types it leaves.
     *
     * @param  Person  $person  The person.
     * @param  LinkType  ...$left  The types left working; none, for every type.
     * @return int How many were used up.
     */
    public function useUpUnusedOf(Person $person, LinkType ...$left): int
    {
        return $this->connections->connection()->transaction(function () use ($person, $left): int {
            $links = SignInLink::query()->where('person_id', $person->id);
            if ($left !== []) {
                $links->whereNotIn('type', array_map(static fn (LinkType $type): string => $type->value, $left));
            }

            return $this->useUp($links);
        });
    }

    /**
     * One pass over every unused link of everyone, run out or not, since a link the clock says has run out
     * works again once the clock is set back: what signing everyone out does to links (R94). A link the
     * database refuses is counted as refused and the rest go on ({@see BulkEnd}).
     *
     * @param  list<array{table: string, id: int}>  $skip  The rows refused earlier in the run, not tried again.
     */
    public function useUpEveryones(array $skip = []): BulkEndResult
    {
        return $this->bulkEnd->pass(static fn (): Builder => SignInLink::query()->whereNull('used_at'), $this->useUpOne(...), $skip);
    }

    /**
     * Use up the unused links a query finds that have not run out, in row order, inside the caller's
     * transaction.
     *
     * @param  Builder<SignInLink>  $links  The links.
     * @return int How many were used up.
     */
    private function useUp(Builder $links): int
    {
        $usedUp = 0;
        foreach ($this->toUseUp($links) as $link) {
            $this->useUpOne($link);
            $usedUp++;
        }

        return $usedUp;
    }

    /**
     * The unused links a query finds that have not run out, in row order, locked.
     *
     * @param  Builder<SignInLink>  $links  The links.
     * @return iterable<SignInLink>
     */
    private function toUseUp(Builder $links): iterable
    {
        return $links->whereNull('used_at')->where('expires_at', '>', $this->now())->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * Use up one link: at now, or at the moment it was made where the clock was set back past it.
     *
     * @param  SignInLink  $link  The link.
     */
    private function useUpOne(SignInLink $link): void
    {
        $link->used_at = BulkEnd::at($this->now(), $link->created_at);
        $link->save();
    }

    /**
     * The address a link was sent to; null for a set-up link, which the command line prints and is sent
     * to no address, or which goes to the sign-in address it sets a password for, and for the link of a
     * sign-in with a temporary password, which is sent nowhere.
     *
     * @param  SignInLink  $link  The link.
     */
    private function sentTo(SignInLink $link): ?string
    {
        if (in_array($link->type, [LinkType::SetUp, LinkType::TemporaryPassword], true)) {
            return null;
        }
        if (in_array($link->type, [LinkType::SignInAddress, LinkType::MessageAddress], true)) {
            return $link->new_address;
        }
        if ($link->type === LinkType::UndoSignInAddress) {
            $previous = SignInAddressChange::query()->whereKey($link->sign_in_address_change_id)->value('previous_address');

            return is_string($previous) ? $previous : null;
        }
        $person = Person::query()->whereKey($link->person_id)->first();

        return $person === null ? null : $this->signInAddresses->findForPerson($person)?->value;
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
