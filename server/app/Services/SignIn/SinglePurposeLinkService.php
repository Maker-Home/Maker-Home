<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\People\Suspensions;
use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SignInSessions;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignIn\SignInSessionKind;
use App\Enums\SignIn\SinglePurposeLinkKind;
use App\Models\People\Person;
use App\Models\SignIn\LinkExchange;
use App\Models\SignIn\SignInSession;
use App\Models\SignIn\SinglePurposeLink;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Seams\SinglePurposeLinkKinds;
use App\Support\SignIn\ExchangedLink;
use App\Support\SignIn\LinkSubjects;
use App\Support\SignIn\SinglePurposeLinkSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Single-purpose links (docs/design.md SEC-32, API-19, API-24, R56): the one place a link is made and
 * exchanged, and the one reader of what a link's token was issued for.
 *
 * A link is issued for one record of its kind's subject, which the record's own part finds
 * ({@see LinkSubjects}) and says still stands ({@see SinglePurposeLinkKinds}), and goes to the person or
 * the address that part names. Its secret is 256 random bits from the system's random source, written in
 * base64url and handed back this once; the link keeps only its SHA-256. It is made in a transaction of
 * its own, by the worker that sends the message, which puts the secret into the notification's secret
 * parameter and nowhere else (R42).
 *
 * Exchanging a secret takes the link's row lock, so two exchanges of one link are one after the other,
 * and works only while the link has not run out, has not been exchanged before where its kind works
 * once, and its record stands. It then makes a sign-in session of the kind `link` for the person or the
 * address the link went to, records the exchange, and issues on that session a token that carries the
 * kind's scope alone, as a personal token is issued. The session lives a setting from then, never past
 * the link's own end, and ends sooner when it sits idle (R33). Any secret that does not work is one
 * answer, `linkRefused`, in the same words, whichever reason it is. No secret, and no token, is written
 * to the log or to any record.
 */
final readonly class SinglePurposeLinkService implements SinglePurposeLinks
{
    /** How many random bytes a secret has. */
    private const int SECRET_BYTES = 32;

    /** The device a link's session names. */
    public const string LINK_DEVICE = 'Single-purpose link';

    /**
     * @param  ConnectionInterface  $database  The transaction a link is made in.
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  How long each kind lives, whether it works once, and its token's life.
     * @param  RandomSource  $random  The secrets.
     * @param  LinkSubjects  $subjects  Finds the record a link is for.
     * @param  SinglePurposeLinkKinds  $kinds  Whether that record still stands.
     * @param  SignInSessions  $sessions  Stamps and checks the session an exchange makes.
     * @param  ClientService  $clients  The client a link's token is issued through.
     * @param  Suspensions  $suspensions  Whether the person a link went to is suspended.
     * @param  LoggerInterface  $log  Notes each link made and exchanged, by its id.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private RandomSource $random,
        private LinkSubjects $subjects,
        private SinglePurposeLinkKinds $kinds,
        private SignInSessions $sessions,
        private ClientService $clients,
        private Suspensions $suspensions,
        private LoggerInterface $log,
    ) {}

    /**
     * Issue a link of a kind for a record.
     *
     * @param  SinglePurposeLinkKind  $kind  The kind.
     * @param  string  $recordId  The public id of the record it is for.
     * @return string|Refusal The secret. Refused with `unavailable` where no part finds the kind's records or
     *                        answers whether one stands, and `notFound` where the record is not there or
     *                        no longer stands.
     */
    #[\Override]
    public function issue(SinglePurposeLinkKind $kind, string $recordId): string|Refusal
    {
        if (! $this->subjects->isAdded($kind->subject()) || ! $this->kinds->isOwned($kind)) {
            return new Refusal(RefusalCode::Unavailable, 'Links of this kind cannot be sent yet.', 'No part finds the records of this kind of link, or answers whether one stands.');
        }
        $subject = PublicId::fromText($recordId) instanceof PublicId ? $this->subjects->find($kind->subject(), $recordId) : null;
        if ($subject === null || ! $this->kinds->stands($kind, $recordId)) {
            return new Refusal(RefusalCode::NotFound, 'There is nothing to send this link for.', 'The record is not there, or no longer stands for a link of this kind.');
        }
        $secret = rtrim(strtr(base64_encode($this->random->bytes(self::SECRET_BYTES)), '+/', '-_'), '=');
        $link = $this->database->transaction(function () use ($kind, $recordId, $subject, $secret): SinglePurposeLink {
            $link = new SinglePurposeLink([
                'kind' => $kind,
                'subject' => $recordId,
                'person_id' => $subject->person?->id,
                'address' => $subject->person === null ? $subject->address : null,
                'fingerprint' => self::fingerprint($secret),
                'expires_at' => $this->now()->addSeconds($this->settings->integer(SinglePurposeLinkSettings::lifetime($kind))),
            ]);
            $link->save();

            return $link;
        });
        $this->log->info('Single-purpose link issued', ['linkId' => $link->public_id, 'kind' => $kind->value]);

        return $secret;
    }

    /**
     * Exchange a link's secret for a token of its kind's scope, inside the caller's transaction.
     *
     * @param  string  $secret  The secret, as it arrived.
     * @param  string  $callerAddress  The caller's address, which the session records it was made from.
     * @return ExchangedLink|Refusal A refusal with code `linkRefused` for a secret that names no link, or a
     *                               link that has run out, was exchanged before and works once, or whose
     *                               record no longer stands, or whose person can no longer be reached.
     */
    public function exchange(#[\SensitiveParameter] string $secret, string $callerAddress): ExchangedLink|Refusal
    {
        return $this->database->transaction(function () use ($secret, $callerAddress): ExchangedLink|Refusal {
            $link = SinglePurposeLink::query()->where('fingerprint', self::fingerprint($secret))->lockForUpdate()->first();
            if ($link === null || ! $this->works($link)) {
                return self::refused();
            }
            $this->clients->personalAccessClient();
            $tokenEnd = $this->now()->addSeconds($this->settings->integer(SinglePurposeLinkSettings::TOKEN_SECONDS));
            $session = new SignInSession([
                'person_id' => $link->person_id,
                'address' => $link->address,
                'kind' => SignInSessionKind::Link,
                'name' => null,
                'device' => self::LINK_DEVICE,
                'made_from_address' => $callerAddress,
                'password_proven_at' => null,
                'emailed_link_proven_at' => null,
                'authenticator_code_proven_at' => null,
                'passkey_proven_at' => null,
                'development_sign_in_proven_at' => null,
                'expires_at' => $tokenEnd->lessThan($link->expires_at) ? $tokenEnd : $link->expires_at,
                'ended_at' => null,
                'end_reason' => null,
            ]);
            $session->save();
            $exchange = new LinkExchange(['single_purpose_link_id' => $link->id, 'sign_in_session_id' => $session->id]);
            $exchange->save();
            $this->sessions->touch($session);
            $token = $session->createToken($link->kind->value, [$link->kind->scope()->value])->accessToken;
            $this->log->info('Single-purpose link exchanged', ['linkId' => $link->public_id, 'kind' => $link->kind->value, 'signInSessionId' => $session->public_id]);

            return new ExchangedLink($token, $session->expires_at ?? $tokenEnd, $link->kind, $link->subject, $session);
        });
    }

    /**
     * The link a link's session was made by exchanging; null for a session of any other kind.
     *
     * @param  SignInSession  $session  The session.
     */
    public function linkOf(SignInSession $session): ?SinglePurposeLink
    {
        if ($session->kind !== SignInSessionKind::Link) {
            return null;
        }

        return LinkExchange::query()->where('sign_in_session_id', $session->id)->first()?->link;
    }

    /**
     * The record a link's session's tokens were issued for: its link's, as the record's part finds it.
     *
     * @param  SignInSession  $session  A link's session.
     */
    public function subjectOf(SignInSession $session): ?Model
    {
        $link = $this->linkOf($session);

        return $link === null ? null : $this->subjects->find($link->kind->subject(), $link->subject)?->record;
    }

    /**
     * When the last link of a kind for a record was exchanged, which is how a screen says a link was
     * opened (PAY-26); null where none was.
     *
     * @param  SinglePurposeLinkKind  $kind  The kind.
     * @param  string  $recordId  The public id of the record.
     */
    public function lastExchangedAt(SinglePurposeLinkKind $kind, string $recordId): ?CarbonImmutable
    {
        $exchange = LinkExchange::query()
            ->whereIn('single_purpose_link_id', SinglePurposeLink::query()->select('id')->where('kind', $kind->value)->where('subject', $recordId))
            ->orderByDesc('id')->first();

        return $exchange?->created_at;
    }

    /**
     * The SHA-256 of a secret, in hexadecimal: what a link keeps of it.
     *
     * @param  string  $secret  The secret.
     */
    public static function fingerprint(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * Whether a link works now: it has not run out, it was not exchanged before where its kind works once,
     * the person it went to, where it went to one, is neither merged away nor suspended, and its record is
     * still found and stands.
     *
     * @param  SinglePurposeLink  $link  The link, locked.
     */
    private function works(SinglePurposeLink $link): bool
    {
        if (! $link->expires_at->greaterThan($this->now())) {
            return false;
        }
        if ($this->settings->boolean(SinglePurposeLinkSettings::worksOnce($link->kind)) && LinkExchange::query()->where('single_purpose_link_id', $link->id)->exists()) {
            return false;
        }
        // The person it went to may since have been merged away or suspended: a session for them would not live.
        if ($link->person_id !== null) {
            $person = Person::query()->whereKey($link->person_id)->first();
            if ($person === null || $person->isMerged() || $this->suspensions->isSuspended($person)) {
                return false;
            }
        }

        return $this->subjects->find($link->kind->subject(), $link->subject) !== null && $this->kinds->stands($link->kind, $link->subject);
    }

    /**
     * The one answer to a secret that does not work, whatever the reason.
     */
    private static function refused(): Refusal
    {
        return new Refusal(RefusalCode::LinkRefused, 'This link does not work. It may have run out or been used already.', 'The secret names no link that works now.');
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
