<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\DoNotSend;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonRecords;
use App\Contracts\RandomSource;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Channel;
use App\Jobs\Notifications\SendPhoneConfirmationCode;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Support\Api\RefusalResponse;
use App\Support\Notifications\Destination;
use App\Support\Notifications\MadePhoneCode;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\PhoneConfirmationNotice;
use App\Support\Notifications\PhoneConfirmationSettings;
use App\Support\Notifications\PhoneConfirmationState;
use App\Support\Notifications\PhoneNumbers;
use App\Support\Notifications\Recipient;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Confirming a person's phone number by a code texted to it and typed back (docs/design.md SEC-14, MSG-9,
 * MSG-6): the one decider of whether a number is confirmed this way, which no text plugin decides. Texts
 * go only to a number its owner confirmed and consented at; this is how a number typed here comes to be
 * confirmed, and the import of consent to texts confirms a number through the same record.
 *
 * Asking ({@see ask()}) reads the person's number for messages as it is on record, in its full form,
 * E.164 ({@see PhoneNumbers::toE164()}). A number confirmed already and on no do-not-send list is answered as confirmed
 * and nothing is sent. Otherwise, under the limits on asking ({@see PhoneCodeLimits}), a new code takes
 * the place of the one before, to work for a while, a setting, and a job is pushed that makes and texts it
 * ({@see sendCode()}): the code is made there, outside the call, so it never stands in the job's row
 * either. It is six digits from the system's random source, kept only as its keyed fingerprint, and goes
 * to the number it was asked for and to no other, by the text plugin's ordinary send, at any hour. A
 * number changed since the asking has no code.
 *
 * Answering ({@see answer()}) is made outside any transaction: the answer is counted against the code
 * before it is checked, so the count stands when the call is refused, and taken back when it was right.
 * Five wrong answers end a code, and each wrong one is also counted against the caller's address as a
 * refused credential is. A right answer marks the number confirmed on the person's record, takes it off
 * the do-not-send list and uses the code up, in one transaction; of two right answers at once, the second
 * finds the code used and is answered as the first. With no code standing, a number confirmed and on no
 * list is answered as confirmed, so a second press does nothing.
 *
 * The code is in no row, no record of the message, no log line, no audit entry and no answer.
 */
final readonly class PhoneConfirmations
{
    /**
     * @param  PersonRecords  $people  The person's number, and the mark that it is confirmed.
     * @param  PhoneConfirmationCodes  $codes  The codes standing.
     * @param  PhoneCodeFingerprints  $fingerprints  The form a number and a code are kept by.
     * @param  PhoneCodeLimits  $limits  The limits on asking.
     * @param  RefusedCredentialLimit  $guesses  Counts a wrong answer against the caller's address.
     * @param  DoNotSend  $doNotSend  Whether texts reach the number, and taking it off the list.
     * @param  MessageTransports  $transports  Whether a transport carries texts.
     * @param  Notifier  $notifier  Sends the code.
     * @param  RandomSource  $random  Makes the code.
     * @param  PublicIdGenerator  $ids  The id of each code.
     * @param  Dispatcher  $jobs  Pushes the job that texts a code.
     * @param  ConnectionInterface  $database  The transaction a right answer is written in.
     * @param  PhoneNumbers  $numbers  Reads the number on record to E.164, the one form texts keep it in.
     * @param  SettingsReader  $settings  A code's life and the organization's name.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private PersonRecords $people,
        private PhoneConfirmationCodes $codes,
        private PhoneCodeFingerprints $fingerprints,
        private PhoneCodeLimits $limits,
        private RefusedCredentialLimit $guesses,
        private DoNotSend $doNotSend,
        private MessageTransports $transports,
        private Notifier $notifier,
        private RandomSource $random,
        private PublicIdGenerator $ids,
        private Dispatcher $jobs,
        private ConnectionInterface $database,
        private PhoneNumbers $numbers,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask for a code to the person's number for messages, inside the call's transaction: the code is made
     * and texted by the job this pushes, which commits with it.
     *
     * @param  Person  $person  Whose number it is.
     * @param  string  $callerAddress  The address the ask comes from, as the caller-address function gave it.
     * @return PhoneConfirmationState|Refusal|RefusalResponse Where it stands: confirmed with nothing sent,
     *                                                        or a code asked for, with when it ends; a
     *                                                        refusal with code `noPhoneOnRecord` where the
     *                                                        person has no number for messages;
     *                                                        `noWorkingChannel` for a number that cannot be
     *                                                        texted, or while no transport carries texts;
     *                                                        the answer `overLimit`, with `Retry-After`, past
     *                                                        a limit on asking.
     */
    public function ask(Person $person, string $callerAddress): PhoneConfirmationState|Refusal|RefusalResponse
    {
        $point = $this->people->phone($person);
        if ($point === null) {
            return new Refusal(RefusalCode::NoPhoneOnRecord, 'There is no phone number on your record to confirm. Add one first.', 'The person has no phone number for messages.');
        }
        $number = $this->fullForm($point);
        if ($number === null) {
            return new Refusal(RefusalCode::NoWorkingChannel, 'This number cannot be texted as it is written. Write it in full, starting with a plus and the country code.', 'The number for messages is not a phone number for texts: written with no plus while no country code is set, or not a number.');
        }
        if ($this->works($point, $number)) {
            return new PhoneConfirmationState($number, true, null);
        }
        if ($this->transports->for(Channel::Text, new Destination($number, null, null, false)) === null) {
            return new Refusal(RefusalCode::NoWorkingChannel, 'Texts cannot be sent now, so no code can be sent. Try again later.', 'No message transport in use carries texts.');
        }
        $over = $this->limits->over($person, $number, $callerAddress);
        if ($over !== null) {
            $this->log->warning('No phone code sent: past a limit on asking', ['personId' => $person->public_id]);

            return $over;
        }
        $this->limits->count($person, $number, $callerAddress);
        $now = $this->now();
        $expiresAt = $now->addSeconds($this->settings->integer(PhoneConfirmationSettings::LIFETIME_SECONDS));
        $codeId = $this->ids->next()->value;
        $this->codes->ask($person->id, $codeId, $this->fingerprints->ofNumber($number), $now, $expiresAt);
        $this->jobs->dispatch(new SendPhoneConfirmationCode($codeId, $person->public_id));
        $this->log->info('Phone code asked for', ['personId' => $person->public_id, 'codeId' => $codeId]);

        return new PhoneConfirmationState($number, false, $expiresAt);
    }

    /**
     * Make a code asked for and text it to its number, in a worker, outside any transaction, as the
     * notifier needs. A code replaced, used or ended meanwhile, one made already by an earlier try, and a
     * number changed since the asking send nothing.
     *
     * @param  string  $codeId  The code's public id.
     * @param  string  $personId  The public id of the person it is for.
     *
     * @throws MessageNotYetSent When the transport could not take the text now, which a text asked for never
     *                           leaves waiting: it fails at once, and the person asks again.
     */
    public function sendCode(string $codeId, string $personId): void
    {
        $made = $this->makeCode($codeId, $personId);
        if ($made === null) {
            return;
        }
        $this->notifier->send(PhoneConfirmationNotice::KEY, new NotificationTarget(
            Recipient::personAtNumber($made->person, $made->number),
            ['organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME), 'minutes' => (string) $made->minutes],
            ['code' => $made->code],
        ), $codeId);
        $this->log->info('Phone code passed on to be sent', ['personId' => $made->person->public_id, 'codeId' => $codeId]);
    }

    /**
     * Make a code asked for: its six digits, whose fingerprint alone is written, once. The text that
     * carries it is {@see sendCode()}'s.
     *
     * @param  string  $codeId  The code's public id.
     * @param  string  $personId  The public id of the person it is for.
     * @return ?MadePhoneCode The code, to be texted; null when nothing is to be sent.
     */
    public function makeCode(string $codeId, string $personId): ?MadePhoneCode
    {
        $code = $this->codes->find($codeId);
        $person = $this->people->find($personId);
        $now = $this->now();
        if ($code === null || $person === null || $code->personKey !== $person->id || $code->codeFingerprint !== null || ! $code->standsAt($now)) {
            $this->log->info('No phone code sent: it was replaced, made already, used or ended', ['codeId' => $codeId]);

            return null;
        }
        $point = $this->people->phone($person);
        $number = $point === null ? null : $this->fullForm($point);
        if ($number === null || ! hash_equals($code->numberFingerprint, $this->fingerprints->ofNumber($number))) {
            $this->log->info('No phone code sent: the number changed since it was asked for', ['personId' => $person->public_id, 'codeId' => $codeId]);

            return null;
        }
        $digits = sprintf('%06d', $this->random->integer(0, 999_999));
        if (! $this->codes->made($codeId, $this->fingerprints->ofCode($codeId, $digits))) {
            return null;
        }
        $minutes = max(1, intdiv($code->expiresAt->getTimestamp() - $now->getTimestamp(), 60));

        return new MadePhoneCode($person, $number, $digits, $minutes);
    }

    /**
     * Answer the code texted to the person's number, outside any transaction.
     *
     * @param  Person  $person  Whose number it is.
     * @param  string  $typed  The code as typed; spaces in it are left out.
     * @param  string  $callerAddress  The address the answer comes from, as the caller-address function gave it.
     * @return PhoneConfirmationState|Refusal|RefusalResponse The number confirmed; a refusal with code
     *                                                        `phoneCodeWrong` for a code that is not the
     *                                                        one texted; `phoneCodeRanOut` where no code
     *                                                        stands for the number on record and it is not
     *                                                        confirmed, or this wrong answer was the code's
     *                                                        last; the answer `overLimit`, with
     *                                                        `Retry-After`, for an address past its number
     *                                                        of refused credentials.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function answer(Person $person, #[\SensitiveParameter] string $typed, string $callerAddress): PhoneConfirmationState|Refusal|RefusalResponse
    {
        $over = $this->guesses->overLimit($callerAddress);
        if ($over !== null) {
            return $over;
        }
        $now = $this->now();
        $counted = $this->codes->countAnswer($person->id, $now);
        $point = $this->people->phone($person);
        $number = $point === null ? null : $this->fullForm($point);
        if ($counted === null || $point === null || $number === null || ! hash_equals($counted->numberFingerprint, $this->fingerprints->ofNumber($number))) {
            return $this->standingWithoutCode($point, $number);
        }
        $digits = (string) preg_replace('/\s+/', '', $typed);
        if ($counted->codeFingerprint === null || ! hash_equals($counted->codeFingerprint, $this->fingerprints->ofCode($counted->publicId, $digits))) {
            $this->log->warning('A wrong phone code was answered', ['personId' => $person->public_id, 'codeId' => $counted->publicId]);
            $limited = $this->guesses->refusedCredential($callerAddress);
            if ($limited !== null) {
                return $limited;
            }

            return $counted->wrongAnswers >= PhoneConfirmationSettings::MOST_WRONG_ANSWERS
                ? self::ranOut('That code was answered wrong too many times. Ask for a new code.')
                : new Refusal(RefusalCode::PhoneCodeWrong, 'That is not the code we texted. Check it and try again.', 'code is not the code texted to the number.', ['code' => 'This is not the code texted to the number.']);
        }

        return $this->database->transaction(function () use ($person, $point, $number, $counted, $now): PhoneConfirmationState|Refusal {
            if (! $this->codes->useUp($counted->rowKey, $now)) {
                // Another right answer used it first: this one was right too, so its count is taken back.
                $this->codes->takeBack($counted->rowKey);

                return $this->standingWithoutCode($this->people->phone($person), $number);
            }
            if (! $this->people->confirmPhone($person, $point->value)) {
                return self::ranOut('Your number changed since the code was sent. Ask for a new code.');
            }
            $this->doNotSend->liftForConfirmedNumber($number);
            $this->log->info('Phone number confirmed by a code', ['personId' => $person->public_id, 'codeId' => $counted->publicId]);

            return new PhoneConfirmationState($number, true, null);
        });
    }

    /**
     * Where it stands when no code takes the answer: confirmed, for a number confirmed already and on no
     * list, and otherwise the refusal that the code ran out.
     *
     * @param  ?ContactPoint  $point  The person's number for messages; null for none.
     * @param  ?string  $number  Its full form; null for none.
     */
    private function standingWithoutCode(?ContactPoint $point, ?string $number): PhoneConfirmationState|Refusal
    {
        return $point !== null && $number !== null && $this->works($point, $number)
            ? new PhoneConfirmationState($number, true, null)
            : self::ranOut('No code is waiting for this number: it expired, was used, or the number changed. Ask for a new code.');
    }

    /**
     * Whether a number is confirmed as its owner's and texts reach it: on no do-not-send list.
     *
     * @param  ContactPoint  $point  The person's number for messages.
     * @param  string  $number  Its full form.
     */
    private function works(ContactPoint $point, string $number): bool
    {
        return $point->confirmed_at !== null && $this->doNotSend->reasonFor($number) === null;
    }

    /**
     * The full form of a person's number for messages, E.164; null where it is no number for texts.
     *
     * @param  ContactPoint  $point  The number.
     */
    private function fullForm(ContactPoint $point): ?string
    {
        return $this->numbers->toE164($point->value);
    }

    /**
     * The refusal that no code stands.
     *
     * @param  string  $words  What the person is told.
     */
    private static function ranOut(string $words): Refusal
    {
        return new Refusal(RefusalCode::PhoneCodeRanOut, $words, 'No code stands for the number on record: none was asked, it ran out, it had its wrong answers, it was used, or the number changed since it was sent. Ask for a new one with beginPhoneConfirmation.');
    }

    /**
     * The moment now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
