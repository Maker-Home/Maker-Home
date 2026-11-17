<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\Suspensions;
use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SignInSessions;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignIn\SignInSessionType;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Models\SignIn\LinkExchange;
use App\Models\SignIn\SignInSession;
use App\Models\SignIn\SinglePurposeLink;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Seams\SinglePurposeLinkTypes;
use App\Support\SignIn\ExchangedLink;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\SignIn\SinglePurposeLinkSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Single-purpose links (docs/design.md SEC-32, API-19, API-24, R56): the one place a link is made and
 * exchanged, the one reader of what a link's token was issued for, and the one decider of whether a link
 * still works.
 *
 * A link is issued for one record of its type's subject, which the record's own part finds
 * ({@see LinkSubjects}) and says still stands ({@see SinglePurposeLinkTypes}), and goes to the person or
 * the address that part names. Its secret is 256 random bits from the system's random source, written in
 * base64url and handed back this once; the link keeps only its SHA-256. It is made in a transaction of
 * its own, by the worker that sends the message, which puts the secret into the notification's secret
 * parameter and nowhere else (R42).
 *
 * A link works while it has not run out, the person it went to is neither merged away nor suspended, and
 * its record is found, still goes to the person or the address the link was sent to, and stands
 * ({@see works()}). That one answer is asked when a secret is exchanged and whenever a link's session is
 * asked whether it is live, so a token stops the moment its record stops standing or changes hands. Once
 * means one completed act and never one opening: a type that works once is used up because its owner
 * answers that the record no longer stands from the act's own transaction on, so a mail scanner that
 * opens the link first spends nothing. Each exchange is recorded all the same, which is how a screen says
 * a link was opened (PAY-26).
 *
 * Exchanging a secret takes the link's row lock, so two exchanges of one link are one after the other,
 * and both are given a token. It makes a sign-in session of the type `link` for the person or the
 * address the link went to, records the exchange, and issues on that session a token that carries the
 * type's scope alone, as a personal token is issued. The session lives to the earliest of a setting from
 * then, the link's own end and the signed token's own end, and ends sooner when it sits idle (R33). Any
 * secret that does not work is one answer, `linkRefused`, in the same words, whichever reason it is. No
 * secret, and no token, is written to the log or to any record.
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
     * @param  SettingsReader  $settings  How long each type lives, and its token's life.
     * @param  RandomSource  $random  The secrets.
     * @param  LinkSubjects  $subjects  Finds the record a link is for.
     * @param  SinglePurposeLinkTypes  $types  Whether that record still stands.
     * @param  SignInSessions  $sessions  Stamps and checks the session an exchange makes.
     * @param  ClientService  $clients  The client a link's token is issued through.
     * @param  Suspensions  $suspensions  Whether the person a link went to is suspended.
     * @param  PersonRecords  $people  The person kept where the record's person was merged into another.
     * @param  LoggerInterface  $log  Notes each link made and exchanged, by its id.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private RandomSource $random,
        private LinkSubjects $subjects,
        private SinglePurposeLinkTypes $types,
        private SignInSessions $sessions,
        private ClientService $clients,
        private Suspensions $suspensions,
        private PersonRecords $people,
        private LoggerInterface $log,
    ) {}

    /**
     * Issue a link of a type for a record.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  string  $recordId  The public id of the record it is for.
     * @return string|Refusal The secret. Refused with `unavailable` where no part finds the type's records or
     *                        answers whether one stands, and `notFound` where the record is not there or
     *                        no longer stands.
     */
    #[\Override]
    public function issue(SinglePurposeLinkType $type, string $recordId): string|Refusal
    {
        if (! $this->subjects->isAdded($type->subject()) || ! $this->types->isOwned($type)) {
            return new Refusal(RefusalCode::Unavailable, 'Links of this type cannot be sent yet.', 'No part finds the records of this type of link, or answers whether one stands.');
        }
        $subject = PublicId::fromText($recordId) instanceof PublicId ? $this->subjects->find($type->subject(), $recordId) : null;
        if ($subject === null || ! $this->types->stands($type, $recordId)) {
            return new Refusal(RefusalCode::NotFound, 'There is nothing to send this link for.', 'The record is not there, or no longer stands for a link of this type.');
        }
        $secret = rtrim(strtr(base64_encode($this->random->bytes(self::SECRET_BYTES)), '+/', '-_'), '=');
        $link = $this->database->transaction(function () use ($type, $recordId, $subject, $secret): SinglePurposeLink {
            $link = new SinglePurposeLink([
                'type' => $type,
                'subject' => $recordId,
                'person_id' => $subject->person?->id,
                'address' => $subject->person === null ? $subject->address : null,
                'fingerprint' => self::fingerprint($secret),
                'expires_at' => $this->now()->addSeconds($this->settings->integer(SinglePurposeLinkSettings::lifetime($type))),
            ]);
            $link->save();

            return $link;
        });
        $this->log->info('Single-purpose link issued', ['linkId' => $link->public_id, 'type' => $type->value]);

        return $secret;
    }

    /**
     * Exchange a link's secret for a token of its type's scope, inside the caller's transaction.
     *
     * @param  string  $secret  The secret, as it arrived.
     * @param  string  $callerAddress  The caller's address, which the session records it was made from.
     * @return ExchangedLink|Refusal A refusal with code `linkRefused` for a secret that names no link, or a
     *                               link that does not work now ({@see works()}).
     */
    public function exchange(#[\SensitiveParameter] string $secret, string $callerAddress): ExchangedLink|Refusal
    {
        return $this->database->transaction(function () use ($secret, $callerAddress): ExchangedLink|Refusal {
            $link = SinglePurposeLink::query()->where('fingerprint', self::fingerprint($secret))->lockForUpdate()->first();
            if ($link === null || ! $this->works($link)) {
                return self::refused();
            }
            $this->clients->personalAccessClient();
            $now = $this->now();
            $tokenEnd = $now->addSeconds($this->settings->integer(SinglePurposeLinkSettings::TOKEN_SECONDS));
            $session = new SignInSession([
                'person_id' => $link->person_id,
                'address' => $link->address,
                'type' => SignInSessionType::Link,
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
            $issued = $session->createToken($link->type->value, [$link->type->scope()->value]);
            $token = $issued->accessToken;
            // The token is signed through the personal access grant, whose own life may be the shortest.
            $signedEnd = $now->addSeconds((int) $issued->expiresIn);
            if ($session->expires_at === null || $signedEnd->lessThan($session->expires_at)) {
                $session->expires_at = $signedEnd;
                $session->save();
            }
            $this->log->info('Single-purpose link exchanged', ['linkId' => $link->public_id, 'type' => $link->type->value, 'signInSessionId' => $session->public_id]);

            return new ExchangedLink($token, $session->expires_at ?? $signedEnd, $link->type, $link->subject, $session);
        });
    }

    /**
     * The public id of the record a link of a type is for, found by the link's secret where the link works
     * now, and nothing exchanged: for the one request that acts on a link's secret with no page and no
     * press, a mail application's one-click unsubscribe (MSG-5, SEC-32). It takes the link's row lock, as
     * an exchange does, and makes no session, records no exchange and issues no token, so the link is used
     * up by nothing here. No secret is logged.
     *
     * @param  SinglePurposeLinkType  $type  The type the request takes.
     * @param  string  $secret  The secret, as it arrived.
     * @return ?string Null for a secret that names no link of the type, or one that does not work now, as
     *                 an exchange would refuse it.
     */
    public function recordOfSecret(SinglePurposeLinkType $type, #[\SensitiveParameter] string $secret): ?string
    {
        return $this->database->transaction(function () use ($type, $secret): ?string {
            $link = SinglePurposeLink::query()->where('fingerprint', self::fingerprint($secret))->where('type', $type->value)->lockForUpdate()->first();

            return $link === null || ! $this->works($link) ? null : $link->subject;
        });
    }

    /**
     * The public id of the link of a type a secret names, whether or not it works now; null for a secret
     * that names no link of the type. It reads, takes no lock, and uses nothing up: what made the link
     * asks it to tell later which of its messages a link came in (MSG-4), and the one-click unsubscribe
     * asks it which link it was given. No secret is logged.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  string  $secret  The secret.
     */
    public function linkIdOfSecret(SinglePurposeLinkType $type, #[\SensitiveParameter] string $secret): ?PublicId
    {
        $publicId = SinglePurposeLink::query()->where('fingerprint', self::fingerprint($secret))->where('type', $type->value)->value('public_id');
        $linkId = is_string($publicId) ? PublicId::fromText($publicId) : null;

        return $linkId instanceof PublicId ? $linkId : null;
    }

    /**
     * The link a link's session was made by exchanging; null for a session of any other type.
     *
     * @param  SignInSession  $session  The session.
     */
    public function linkOf(SignInSession $session): ?SinglePurposeLink
    {
        if ($session->type !== SignInSessionType::Link) {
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

        return $link === null ? null : $this->subjects->find($link->type->subject(), $link->subject)?->record;
    }

    /**
     * Whether the link a link's session was exchanged from still works ({@see works()}): asked whenever the
     * session is asked whether it is live, so its tokens stop the moment the link would be refused at an
     * exchange. False for a session that no link was exchanged for.
     *
     * @param  SignInSession  $session  A link's session.
     */
    public function stillWorks(SignInSession $session): bool
    {
        $link = $this->linkOf($session);

        return $link !== null && $this->works($link);
    }

    /**
     * The public id of the link a session was made by exchanging; null for a session no link was
     * exchanged for, or one that is not there.
     *
     * @param  PublicId  $signInSessionId  The session's public id.
     */
    #[\Override]
    public function linkIdOf(PublicId $signInSessionId): ?PublicId
    {
        $publicId = SinglePurposeLink::query()
            ->whereIn('id', LinkExchange::query()->select('single_purpose_link_id')->whereIn('sign_in_session_id', SignInSession::query()->select('id')->where('public_id', $signInSessionId->value)->where('type', SignInSessionType::Link->value)))
            ->value('public_id');

        $linkId = is_string($publicId) ? PublicId::fromText($publicId) : null;

        return $linkId instanceof PublicId ? $linkId : null;
    }

    /**
     * Make a record's links of one type, and the link sessions exchanged from them, go to another person,
     * each row locked in turn and saved through the audit path.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  string  $recordId  The public id of the record.
     * @param  Person  $person  The person they go to now.
     */
    #[\Override]
    public function moveToPerson(SinglePurposeLinkType $type, string $recordId, Person $person): void
    {
        $links = SinglePurposeLink::query()->where('type', $type->value)->where('subject', $recordId)->whereNotNull('person_id');
        foreach ((clone $links)->orderBy('id')->lockForUpdate()->get() as $link) {
            $link->person_id = $person->id;
            $link->save();
        }
        $sessions = SignInSession::query()->where('type', SignInSessionType::Link->value)
            ->whereIn('id', LinkExchange::query()->select('sign_in_session_id')->whereIn('single_purpose_link_id', (clone $links)->select('id')));
        foreach ($sessions->orderBy('id')->lockForUpdate()->get() as $session) {
            $session->person_id = $person->id;
            $session->save();
        }
    }

    /**
     * When the last link of a type for a record was exchanged, which is how a screen says a link was
     * opened (PAY-26); null where none was.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  string  $recordId  The public id of the record.
     */
    public function lastExchangedAt(SinglePurposeLinkType $type, string $recordId): ?CarbonImmutable
    {
        $exchange = LinkExchange::query()
            ->whereIn('single_purpose_link_id', SinglePurposeLink::query()->select('id')->where('type', $type->value)->where('subject', $recordId))
            ->orderByDesc('id')->first();

        return $exchange?->created_at;
    }

    /**
     * When the last link of a type for each of some records was exchanged, read for them all in one
     * statement, for a list that shows when each was opened; a record none was opened for is left out.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  list<string>  $recordIds  The public ids of the records.
     * @return array<string, CarbonImmutable> By the record's public id.
     */
    public function lastExchangedAtOf(SinglePurposeLinkType $type, array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }
        $rows = LinkExchange::query()->join('single_purpose_links', 'single_purpose_links.id', '=', 'link_exchanges.single_purpose_link_id')
            ->where('single_purpose_links.type', $type->value)->whereIn('single_purpose_links.subject', $recordIds)
            ->groupBy('single_purpose_links.subject')
            ->selectRaw('single_purpose_links.subject as subject, max(link_exchanges.created_at) as opened_at')->toBase()->get();
        $opened = [];
        foreach ($rows as $row) {
            $opened[(string) $row->subject] = CarbonImmutable::parse((string) $row->opened_at);
        }

        return $opened;
    }

    /**
     * When the newest link of a type for each of some records runs out, read for them all in one
     * statement; a record none was issued for is left out.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  list<string>  $recordIds  The public ids of the records.
     * @return array<string, CarbonImmutable> By the record's public id.
     */
    public function newestExpiresAtOf(SinglePurposeLinkType $type, array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }
        $rows = SinglePurposeLink::query()->where('type', $type->value)->whereIn('subject', $recordIds)
            ->groupBy('subject')->selectRaw('subject, max(expires_at) as expires_at')->toBase()->get();
        $expires = [];
        foreach ($rows as $row) {
            $expires[(string) $row->subject] = CarbonImmutable::parse((string) $row->expires_at);
        }

        return $expires;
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
     * Whether a link works now, the one answer at an exchange and at every use of its token: it has not
     * run out; the person it went to, where it went to one, is neither merged away nor suspended; and its
     * record is still found, still goes to whom the link was sent, and stands. A record goes to the person
     * the link was sent to where its part names that person, or a person since merged into them, and to
     * the address the link was sent to where its part names that same address and no person. A link that
     * works once stops here because its record no longer stands once its act is done.
     *
     * @param  SinglePurposeLink  $link  The link.
     */
    private function works(SinglePurposeLink $link): bool
    {
        if (! $link->expires_at->greaterThan($this->now())) {
            return false;
        }
        // The person it went to may since have been merged away or suspended: a session for them would not live.
        $person = null;
        if ($link->person_id !== null) {
            $person = Person::query()->whereKey($link->person_id)->first();
            if ($person === null || $person->isMerged() || $this->suspensions->isSuspended($person)) {
                return false;
            }
        }
        $subject = $this->subjects->find($link->type->subject(), $link->subject);

        return $subject !== null && $this->goesTo($subject, $link, $person) && $this->types->stands($link->type, $link->subject);
    }

    /**
     * Whether a record, as its part finds it now, still goes to whom a link for it was sent.
     *
     * @param  LinkSubject  $subject  The record and whom it goes to now.
     * @param  SinglePurposeLink  $link  The link.
     * @param  ?Person  $person  The person the link was sent to, as it stands; null for a link to an address.
     */
    private function goesTo(LinkSubject $subject, SinglePurposeLink $link, ?Person $person): bool
    {
        if ($person === null) {
            return $subject->person === null && $subject->address === $link->address;
        }
        if ($subject->person === null) {
            return false;
        }
        $named = $subject->person->public_id;

        return ($this->people->keptFor([$named])[$named] ?? $named) === $person->public_id;
    }

    /**
     * The one answer to a secret that does not work, whatever the reason.
     */
    private static function refused(): Refusal
    {
        return new Refusal(RefusalCode::LinkRefused, 'This link does not work. It may have expired or already been used.', 'The secret names no link that works now.');
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
