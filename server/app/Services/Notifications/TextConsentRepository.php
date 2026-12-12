<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\NamedLock;
use App\Contracts\Notifications\TextConsents;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\NotificationTextConsentEnding;
use App\Enums\Notifications\NotificationTextConsentPlace;
use App\Models\Notifications\TextConsent;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Support\Notifications\PhoneNumbers;
use App\Support\Notifications\TextSettings;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * People's consent to texts (docs/design.md MSG-9, NTF-2): the one writer of `text_consents` and the
 * reader of whether a person may be texted now ({@see TextConsents}).
 *
 * A consent is given at the person's own number for messages, which must have been confirmed as theirs,
 * and with the version of the wording they were shown, which must be the current one; the wording is kept
 * on the consent as it was shown, and the number in the one form texts keep it in, E.164
 * ({@see PhoneNumbers::toE164()}), so a reply that says stop is compared with it in that form and a
 * transport is handed it. A number that cannot be read to that form is given no consent. A person holds at most one consent that is not withdrawn: giving one at
 * another number, or for another wording, withdraws the one they held first, and giving the same one
 * again changes nothing. A withdrawal, by the person or an admin or by a reply that said stop from the
 * number, ends it and changes nothing else, so the record stays as evidence. A person may be texted while
 * their consent stands at the number that is still their confirmed number for messages, and while the
 * wording they agreed to is the one in force: a number changed since is not texted, and neither is one
 * whose consent was given to words since changed, until the person agrees again (MSG-9, MSG-11). Neither
 * consent is given again by itself.
 *
 * Every write is made under a lock named for the person, in a transaction, so two at once for one person
 * end as one standing consent.
 */
final readonly class TextConsentRepository implements TextConsents
{
    /** The front of the name of the lock a person's consent is written under, before their row key. */
    private const string LOCK = 'textConsent.person.';

    /** How long a write waits for another one for the same person. */
    private const float LOCK_WAIT_SECONDS = 5.0;

    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a write is made in. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The lock a person's consent is written under.
     * @param  PersonRepository  $people  The person's number for messages.
     * @param  SettingsReader  $settings  The wording.
     * @param  ClockInterface  $clock  When it was given or withdrawn.
     * @param  LoggerInterface  $log  The log.
     * @param  PhoneNumbers  $numbers  Reads a number to the one form texts keep it in.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private PersonRepository $people,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private PhoneNumbers $numbers,
    ) {}

    /**
     * The wording a person is shown when they consent, as it stands now.
     */
    public function wording(): string
    {
        return $this->settings->text(TextSettings::CONSENT_WORDING);
    }

    /**
     * The version of the wording as it stands now.
     */
    public function wordingVersion(): string
    {
        return TextSettings::versionOf($this->wording());
    }

    /**
     * The person's consent that is not withdrawn; null when they hold none, and while the table's
     * migration is pending, so nobody is texted until it is applied. Inside a transaction the read runs
     * under a savepoint, so a missing table leaves the transaction around it usable.
     *
     * @param  Person  $person  The person.
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function standing(Person $person): ?TextConsent
    {
        $read = static fn (): ?TextConsent => TextConsent::query()->where('person_id', $person->id)->whereNull('withdrawn_at')->first();
        try {
            return $this->connections->connection()->transactionLevel() > 0 ? $this->connections->connection()->transaction($read) : $read();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return null;
            }
            throw $exception;
        }
    }

    /**
     * The number the person may be texted at now, in E.164: their confirmed number for messages, where
     * their standing consent was given at it under the wording in force.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function findNumber(Person $person): ?string
    {
        $consent = $this->standing($person);
        if ($consent === null || $consent->wording_version !== $this->wordingVersion()) {
            return null;
        }
        $confirmed = $this->confirmedNumber($person);

        return $confirmed !== null && $confirmed === $consent->phone ? $confirmed : null;
    }

    /**
     * Whether each of some people may be texted now, their standing consents read at once, and while the
     * table's migration is pending nobody.
     *
     * @param  list<Person>  $people  The people.
     * @param  array<int, ?ContactPoint>  $phones  Each one's number for messages as already read, by their row keys.
     * @return array<int, bool> By the people's row keys.
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    #[\Override]
    public function canBeTextedByPerson(array $people, array $phones): array
    {
        $answers = [];
        foreach ($people as $person) {
            $answers[$person->id] = false;
        }
        if ($people === []) {
            return $answers;
        }
        $keys = array_map(static fn (Person $person): int => $person->id, $people);
        $read = static fn (): array => array_values(TextConsent::query()->whereIn('person_id', $keys)->whereNull('withdrawn_at')->get()->all());
        try {
            /** @var list<TextConsent> $consents */
            $consents = $this->connections->connection()->transactionLevel() > 0 ? $this->connections->connection()->transaction($read) : $read();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return $answers;
            }
            throw $exception;
        }
        if ($consents === []) {
            return $answers;
        }
        $version = $this->wordingVersion();
        foreach ($consents as $consent) {
            $confirmed = $this->confirmed($phones[$consent->person_id] ?? null);
            if ($consent->wording_version === $version && $confirmed !== null && $confirmed === $consent->phone) {
                $answers[$consent->person_id] = true;
            }
        }

        return $answers;
    }

    /**
     * Record that a person consents to texts at a number, with the wording they were shown.
     *
     * @param  Person  $person  The person.
     * @param  string  $phone  The number, as typed.
     * @param  string  $wordingVersion  The version of the wording they were shown.
     * @param  NotificationTextConsentPlace  $place  Where they gave it.
     * @return TextConsent|Refusal The consent that stands; a refusal with code `phoneNotConfirmed`, naming
     *                             `phone`, for a number that is not their own number for messages
     *                             confirmed as theirs, or that cannot be read to E.164; `consentWordingChanged`, naming `wordingVersion`,
     *                             for a version that is not the wording's current one.
     */
    public function give(Person $person, string $phone, string $wordingVersion, NotificationTextConsentPlace $place): TextConsent|Refusal
    {
        $number = $this->numbers->toE164($phone);
        if ($number === null || $number !== $this->confirmedNumber($person)) {
            return new Refusal(RefusalCode::PhoneNotConfirmed, 'Texts go only to your own number, once it is confirmed as yours.', 'phone is not the person\'s number for messages, or that number was not confirmed.', ['phone' => 'This is not the person\'s confirmed number for messages.']);
        }
        $wording = $this->wording();
        if ($wordingVersion !== TextSettings::versionOf($wording)) {
            return new Refusal(RefusalCode::ConsentWordingChanged, 'The wording of the consent was changed. Read it again before you agree.', 'wordingVersion is not the version of the current consent wording.', ['wordingVersion' => 'This is not the current wording\'s version.']);
        }

        return $this->connections->connection()->transaction(function () use ($person, $number, $wording, $wordingVersion, $place): TextConsent {
            $this->lock($person);
            $standing = $this->standing($person);
            if ($standing !== null && $standing->phone === $number && $standing->wording_version === $wordingVersion) {
                return $standing;
            }
            if ($standing !== null) {
                $this->end($standing, NotificationTextConsentEnding::Withdrawn);
            }
            $consent = new TextConsent([
                'person_id' => $person->id,
                'phone' => $number,
                'wording' => $wording,
                'wording_version' => $wordingVersion,
                'place' => $place,
                'given_at' => $this->now(),
            ]);
            $consent->save();
            $this->log->info('Consent to texts given', ['personId' => $person->public_id, 'consentId' => $consent->public_id, 'place' => $place->value]);

            return $consent;
        });
    }

    /**
     * Withdraw the person's consent.
     *
     * @param  Person  $person  The person.
     * @param  NotificationTextConsentEnding  $ending  How it was withdrawn.
     * @return ?TextConsent The consent withdrawn; null when they held none.
     */
    public function withdraw(Person $person, NotificationTextConsentEnding $ending): ?TextConsent
    {
        return $this->connections->connection()->transaction(function () use ($person, $ending): ?TextConsent {
            $this->lock($person);
            $standing = $this->standing($person);
            if ($standing === null) {
                return null;
            }
            $this->end($standing, $ending);

            return $standing;
        });
    }

    /**
     * Withdraw every standing consent at a number, as a reply that said stop from it asks (MSG-9): the
     * person whose number it is is texted nothing more there. The number is read to E.164, as every
     * consent's number is, and compared in that form. A number nobody consented at changes nothing.
     *
     * @param  string  $from  The number the reply came from, in the transport's own form.
     * @return int How many consents were withdrawn.
     */
    public function stopAt(string $from): int
    {
        $number = $this->numbers->toE164($from);
        if ($number === null) {
            return 0;
        }

        return $this->connections->connection()->transaction(function () use ($number): int {
            $ended = 0;
            $standing = TextConsent::query()->whereNull('withdrawn_at')->where('phone', $number)->orderBy('id')->get();
            foreach ($standing as $consent) {
                $person = Person::query()->whereKey($consent->person_id)->first();
                if ($person !== null && $this->withdraw($person, NotificationTextConsentEnding::StopReply) !== null) {
                    $ended++;
                }
            }

            return $ended;
        });
    }

    /**
     * Every consent the person gave, the newest first.
     *
     * @param  Person  $person  The person.
     * @return list<TextConsent>
     */
    public function historyOf(Person $person): array
    {
        return array_values(TextConsent::query()->where('person_id', $person->id)->orderByDesc('given_at')->orderByDesc('id')->get()->all());
    }

    /**
     * Move the consents of a person merged to the person kept (MEM-14). Where both hold one that stands,
     * the merged person's is withdrawn first, so the kept person holds one; every consent stays, as
     * evidence.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveForMerge(PersonMerge $merge): void
    {
        $merged = $this->standing($merge->from);
        if ($merged !== null && $this->standing($merge->to) !== null) {
            $this->end($merged, NotificationTextConsentEnding::Withdrawn);
        }
        foreach (TextConsent::query()->where('person_id', $merge->from->id)->orderBy('id')->get() as $consent) {
            $consent->person_id = $merge->to->id;
            $consent->save();
        }
    }

    /**
     * The person's number for messages, in E.164, where it was confirmed as theirs and still works; null
     * otherwise, and where it cannot be read to that form.
     *
     * @param  Person  $person  The person.
     */
    private function confirmedNumber(Person $person): ?string
    {
        return $this->confirmed($this->people->getPhone($person));
    }

    /**
     * A number for messages in E.164, where it was confirmed as the person's and still works.
     *
     * @param  ?ContactPoint  $point  The number; null for none.
     */
    private function confirmed(?ContactPoint $point): ?string
    {
        if ($point === null || $point->confirmed_at === null || $point->suppression_reason !== null) {
            return null;
        }

        return $this->numbers->toE164($point->value);
    }

    /**
     * End one consent.
     *
     * @param  TextConsent  $consent  The consent, standing.
     * @param  NotificationTextConsentEnding  $ending  How.
     */
    private function end(TextConsent $consent, NotificationTextConsentEnding $ending): void
    {
        $consent->withdrawn_at = $this->now();
        $consent->ending = $ending;
        $consent->save();
        $this->log->info('Consent to texts withdrawn', ['consentId' => $consent->public_id, 'ending' => $ending->value]);
    }

    /**
     * Take the lock a person's consent is written under, until the caller's transaction ends: every write of it
     * takes it, and so does the check of a write's `If-Match` (docs/design.md API-26) before it reads the consent.
     *
     * @param  Person  $person  The person.
     *
     * @throws \RuntimeException When another write for the person holds it past the wait.
     */
    public function lock(Person $person): void
    {
        if (! $this->locks->acquireForTransaction(self::LOCK.$person->id, self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another write of the person\'s consent to texts held its lock.');
        }
    }

    /**
     * The moment now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
