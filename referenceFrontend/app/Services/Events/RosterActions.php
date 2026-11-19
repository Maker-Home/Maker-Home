<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\ChangeEventCheckInRequest;
use App\ApiClient\CheckInRegistrationRequest;
use App\ApiClient\EventCheckIn;
use App\ApiClient\IdentityDocumentType;
use App\ApiClient\Omitted;
use App\ApiClient\RecordRegistrationIdentityCheckRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\Registrant;
use App\ApiClient\SetRegistrationCompletionRequest;
use App\Contracts\RandomSource;
use App\Enums\ScanTone;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Events\MeetingChoice;
use App\Support\Events\RosterLine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * The marks of a roster (docs/design.md POR-12, EVT-9, EVT-10, EVT-24, AGR-6), for any page that takes
 * attendance: each press calls its one operation and goes back to the page it names. A mark set goes back
 * with one sentence that says what was marked, with the person's name ({@see self::markedLine()}), which
 * a press made in place says as a notice where the person is looking; a refusal goes back with the server's words, kept under the
 * form's name ({@see self::form()}), or with the dialog that confirms it is you where the second factor is
 * needed again ({@see FormOutcome}). Submitting attendance goes to the page given for it, with
 * {@see self::SUBMITTED} where that page does not say so by itself.
 *
 * A scanned code ({@see self::scan()}) goes back with one line for the scan panel, in one of its three
 * tones, kept for the next page under {@see self::SCANNED}. The code is a credential: it is passed on in
 * the call's body and kept nowhere, never flashed back as old input (App\Support\SecretFields).
 *
 * A check-in too early (EVT-9) is answered `tooEarly`, kept under the form's name, and the page draws the
 * confirm box that sends it again with `allowEarly` ({@see EarlyCheckIns}). Once a check-in so sent is
 * taken, the meeting is remembered as confirmed by that person, and every check-in and scan at it after
 * is sent with `allowEarly`. A scan is never sent again, since its code is kept nowhere: it is answered
 * in the scan panel's line, whose Check in confirms the meeting alone, and the panel asks for the code
 * again.
 *
 * The ID check step (CERT-15, MEM-18): Check ID records the check and then, where a photo was given,
 * keeps it as the person's orientation photo, and Photo keeps one alone. The photo's bytes go to the API
 * as they came, as the person's own photo does, and are kept nowhere: the file is taken off the request
 * before anything is flashed back.
 */
final readonly class RosterActions
{
    /** What a page says once attendance is submitted. */
    public const string SUBMITTED = 'Attendance submitted';

    /** The name of the form that submits attendance, as its refusal names it. */
    public const string SUBMIT_FORM = 'submitAttendance';

    /** The form field that carries Late. */
    public const string LATE = 'late';

    /** The form field that carries Left early. */
    public const string LEFT_EARLY = 'leftEarly';

    /**
     * The form field that carries the certifications ticked as earned. The form always sends it once
     * empty, so a form with no box ticked still says that none was earned.
     */
    public const string CERTIFICATIONS = 'certificationIds';

    /** The form field that carries how many of a person's guests came. */
    public const string GUESTS_PRESENT = 'guestsPresent';

    /** The form field that carries the type of document an ID was checked on. */
    public const string DOCUMENT_TYPE = 'documentType';

    /** The form field that carries the orientation photo. */
    public const string PHOTO = 'photo';

    /**
     * The form field each form of a person's sheet carries (<x-roster.sheet>), so its refusal goes back
     * to the sheet, where it was pressed, and not to the roster.
     */
    public const string FROM_SHEET = 'fromSheet';

    /** The form field that carries the code scanned. */
    public const string CREDENTIAL = 'credential';

    /** The name the scan's form is refused under, and its answer kept for the next page. */
    public const string SCANNED = 'scan';

    /** The id of the scan panel's form that confirms a meeting early, which Check in under a scan too early sends. */
    public const string EARLY_FORM = 'scanEarly';

    /** What the panel says once a meeting is confirmed early from a scan's answer. */
    public const string SCAN_AGAIN = 'Scan the code again to check them in.';

    /** What the panel says where the server may have taken a scan and gave no answer. */
    public const string MAY_HAVE_GONE_THROUGH = 'This may have gone through. Check the roster.';

    /** What a page says once a check-in is undone, whose answer names nobody. */
    public const string UNDONE = 'The check-in is undone.';

    /** Late, as the sentence that it was set names it ({@see self::markedLine()}). */
    public const string MARK_LATE = 'late';

    /** Left early, as the sentence that it was set names it. */
    public const string MARK_LEFT_EARLY = 'as leaving early';

    /** A no-show, as the sentence that it was set names it. */
    public const string MARK_NO_SHOW = 'a no-show';

    /** Completed, as the sentence that it was set names it. */
    public const string MARK_COMPLETED = 'completed';

    /** How many random bytes a scan's idempotency key is made of. */
    private const int KEY_BYTES = 16;

    /** The refusals after which a scan's outcome is not known. */
    private const array UNSURE = [RefusalCode::Unavailable, RefusalCode::Unexpected, RefusalCode::IdempotencyKeyInFlight];

    /** The refusals that lead somewhere, as every control of the roster leads: the second factor, a reauthentication, signing in again. */
    private const array LEADING = [RefusalCode::SecondFactorNeeded, RefusalCode::ReauthenticationNeeded, RefusalCode::SignInNeeded];

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the page, with a refusal or the dialog.
     * @param  AdminFeedback  $feedback  Where a scan's answer is kept for the next page.
     * @param  RefusalsForPeople  $refusals  A refusal of a scan as the panel shows it, the developer's message logged.
     * @param  RandomSource  $random  Where a scan's idempotency key comes from.
     * @param  OrganizationTime  $organization  The time zone a time is written in.
     * @param  EarlyCheckIns  $early  Whether the class was confirmed early.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private RandomSource $random,
        private OrganizationTime $organization,
        private EarlyCheckIns $early,
    ) {}

    /**
     * The name a row's form is refused under: its control and the registration, so the key it carries is
     * put back for that one form alone ({@see IdempotencyKeys}).
     *
     * @param  string  $control  The control: `checkIn`, `noShow`, `completion`, `identityCheck` or `orientationPhoto`.
     * @param  string  $registrationId  The registration.
     */
    public static function form(string $control, string $registrationId): string
    {
        return $control.'.'.$registrationId;
    }

    /**
     * Whether attendance can be submitted now, by the server's own rule as the class's answer shows it:
     * its last meeting has started and its attendance is not submitted. Only then is the submit button
     * drawn; at the edge of a minute the server's refusal is shown in its own words.
     *
     * @param  CalendarEvent  $event  The class.
     * @param  \DateTimeImmutable  $now  The moment now.
     */
    public static function submittable(CalendarEvent $event, \DateTimeImmutable $now): bool
    {
        $last = MeetingChoice::last($event->meetings);

        return $event->attendanceSubmittedAt === null && $last !== null && $last->startsAt <= $now;
    }

    /**
     * What the button that submits attendance, and the title and the button of its confirm, read: for a
     * timed class submitting also ends it, and says so, and no End class is drawn beside it (INS-2).
     *
     * @param  bool  $timed  Whether the class is timed.
     */
    public static function submitLabel(bool $timed): string
    {
        return $timed ? 'Submit attendance and end class' : 'Submit attendance';
    }

    /**
     * The line the box that confirms Submit attendance adds where a walk-in of the class is paying: they
     * are on no roster until paid, and attendance is submitted whatever their payment is doing (EVT-40).
     *
     * @param  int  $paying  How many are paying with an event walk-in code.
     */
    public static function stillPaying(int $paying): ?string
    {
        return $paying > 0 ? 'A person is still paying. They won\'t be on this roster if you submit now.' : null;
    }

    /**
     * The words of the box that confirms Submit attendance: how many are checked in, how many completed
     * and how many did not come, of the roster as it stands.
     *
     * @param  list<RosterLine>  $lines  The roster.
     */
    public static function counts(array $lines): string
    {
        $attended = count(array_filter($lines, static fn (RosterLine $line): bool => $line->attended));
        $completed = count(array_filter($lines, static fn (RosterLine $line): bool => $line->completed));

        return $attended.' checked in, '.$completed.' completed, '.(count($lines) - $attended).' did not come.';
    }

    /**
     * What a page says once a mark of a person is set or cleared, said where the person is looking
     * (public/assets/parts.js): "{name} is marked late.", or "{name} is no longer marked late.". The
     * practice class says it with a made-up name.
     *
     * @param  string  $name  The person's name.
     * @param  string  $mark  The mark, as the sentence names it ({@see self::MARK_LATE} and the others).
     * @param  bool  $set  Whether it was set, or cleared.
     */
    public static function markedLine(string $name, string $mark, bool $set): string
    {
        return $name.($set ? ' is marked ' : ' is no longer marked ').$mark.'.';
    }

    /**
     * Check a person in at a meeting (`checkInRegistration`), with the form's idempotency key, and with
     * `allowEarly` where the form confirms it or the class was confirmed early already. Taken, the page
     * says so in the scan panel's words: "{name} is checked in.", or that they arrived and wait on the
     * waiver.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting.
     * @param  string  $registrationId  The registration.
     * @param  string  $backTo  The page's address.
     */
    public function checkIn(Request $request, string $eventId, string $meetingId, string $registrationId, string $backTo): RedirectResponse
    {
        $early = $this->early->allowed($request, $meetingId);
        $answer = $this->api->checkInRegistration($eventId, new CheckInRegistrationRequest(meetingId: $meetingId, eventRegistrationId: $registrationId, allowEarly: $early ? true : Omitted::Field), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($early && $answer instanceof EventCheckIn) {
            $this->early->remember($meetingId);
        }
        if ($answer instanceof EventCheckIn) {
            return $this->outcome->done($request, $backTo, self::accepted($answer)[0]);
        }

        return $this->after($request, $answer, 'checkInRegistration', self::form('checkIn', $registrationId), $backTo);
    }

    /**
     * Check a person in at a meeting by the code they showed (`checkInRegistration` with `credential`),
     * with an idempotency key made for this one scan, since a code scanned is sent once. The answer is
     * kept for the scan panel under {@see self::SCANNED}: accepted, "{name} is checked in."; a warning
     * where the waiver waits, where the person was checked in already (at the time the refusal carries,
     * else in the server's words), or where the server may have taken it and gave no answer; refused, in
     * the server's words, for any other refusal. A refusal that asks for the second factor, a
     * reauthentication or a new sign-in goes back as every mark's does ({@see FormOutcome}), and the code,
     * never kept, is not sent again. A scan too early is answered in the panel's line too, as a warning
     * in the server's words, which the card follows with a button, Check in, that sends the scan form's
     * confirmation with no code ({@see self::EARLY_FORM}): that confirms the meeting early, and the panel
     * asks for the code again. A scan at a meeting confirmed early is sent with `allowEarly`.
     *
     * @param  Request  $request  The form, with the code scanned.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting.
     * @param  string  $backTo  The page's address.
     */
    public function scan(Request $request, string $eventId, string $meetingId, string $backTo): RedirectResponse
    {
        $credential = FormInput::text($request, self::CREDENTIAL);
        if ($credential === '' && EarlyCheckIns::confirming($request)) {
            $this->early->remember($meetingId);
            $this->feedback->keep(self::SCANNED, ['answer' => self::SCAN_AGAIN, 'tone' => ScanTone::Warning->value, 'notRegistered' => null]);

            return new RedirectResponse($backTo, 303);
        }
        $answer = $this->api->checkInRegistration($eventId, new CheckInRegistrationRequest(meetingId: $meetingId, credential: $credential, allowEarly: $this->early->confirmed($meetingId) ? true : Omitted::Field), bin2hex($this->random->bytes(self::KEY_BYTES)));
        if ($answer instanceof Refusal && in_array(RefusalCode::tryFrom($answer->error->code), self::LEADING, true)) {
            return $this->outcome->refused($request, $answer, 'checkInRegistration', self::SCANNED, $backTo);
        }
        [$words, $tone] = $answer instanceof EventCheckIn ? self::accepted($answer) : $this->refused($answer);
        $notRegistered = $answer instanceof Refusal && $answer->error->code === RefusalCode::NotRegistered->value;
        $tooEarly = $answer instanceof Refusal && $answer->error->code === RefusalCode::TooEarly->value;
        $this->feedback->keep(self::SCANNED, ['answer' => $words, 'tone' => $tone->value, 'notRegistered' => $notRegistered ? '1' : null, 'tooEarly' => $tooEarly ? '1' : null]);

        return new RedirectResponse($backTo, 303);
    }

    /**
     * The scan panel's answer kept for this page: its line, its tone, whether the person scanned is not
     * registered, which the teaching card answers with the offer to add them as an event walk-in
     * (EVT-40), and whether the scan came too early, which it answers with Check in (EVT-9).
     *
     * @return ?array{answer: string, tone: ScanTone, notRegistered: bool, tooEarly: bool} Null where no scan was answered.
     */
    public function scanned(): ?array
    {
        $kept = $this->feedback->kept(self::SCANNED);
        $answer = $kept['answer'] ?? null;
        $tone = ScanTone::tryFrom($kept['tone'] ?? '');
        if ($answer === null || $answer === '' || $tone === null) {
            return null;
        }

        return ['answer' => $answer, 'tone' => $tone, 'notRegistered' => ($kept['notRegistered'] ?? null) === '1', 'tooEarly' => ($kept['tooEarly'] ?? null) === '1'];
    }

    /**
     * Set or clear Late or Left early on a check-in (`changeEventCheckIn`): the field the form sends, `1`
     * to set it and `0` to clear it. A field with any other value is not sent. How many guests came
     * ({@see self::GUESTS_PRESENT}) is sent where the form sends a whole number, and the server holds it
     * to the guests the registration brings. Done, the page says what was marked, with the name; a count
     * of guests sent from the person's sheet goes back to the sheet, which stays open for the next step,
     * as its refusal does.
     *
     * @param  Request  $request  The form.
     * @param  string  $checkInId  The check-in.
     * @param  string  $registrationId  Its registration, which names the form.
     * @param  string  $backTo  The page's address.
     * @param  ?string  $sheetAt  The person's sheet, where a refusal of a press there goes back to; null for none.
     */
    public function changeCheckIn(Request $request, string $checkInId, string $registrationId, string $backTo, ?string $sheetAt = null): RedirectResponse
    {
        $late = self::mark($request, self::LATE);
        $leftEarly = self::mark($request, self::LEFT_EARLY);
        $guests = self::count($request, self::GUESTS_PRESENT);
        $answer = $this->api->changeEventCheckIn($checkInId, new ChangeEventCheckInRequest($late, $leftEarly, $guests));
        if (! $answer instanceof EventCheckIn) {
            return $this->after($request, $answer, 'changeEventCheckIn', self::form('checkIn', $registrationId), $backTo, $sheetAt);
        }
        if (is_int($guests) && $sheetAt !== null && FormInput::sent($request, self::FROM_SHEET) === '1') {
            return new RedirectResponse($sheetAt, 303);
        }
        $done = match (true) {
            is_bool($late) => self::markedLine($answer->person->name, self::MARK_LATE, $late),
            is_bool($leftEarly) => self::markedLine($answer->person->name, self::MARK_LEFT_EARLY, $leftEarly),
            default => null,
        };

        return $done === null ? new RedirectResponse($backTo, 303) : $this->outcome->done($request, $backTo, $done);
    }

    /**
     * Undo a check-in (`removeEventCheckIn`).
     *
     * @param  Request  $request  The form.
     * @param  string  $checkInId  The check-in.
     * @param  string  $registrationId  Its registration, which names the form.
     * @param  string  $backTo  The page's address.
     * @param  ?string  $sheetAt  The person's sheet, where a refusal of a press there goes back to; null for none.
     */
    public function removeCheckIn(Request $request, string $checkInId, string $registrationId, string $backTo, ?string $sheetAt = null): RedirectResponse
    {
        return $this->after($request, $this->api->removeEventCheckIn($checkInId), 'removeEventCheckIn', self::form('checkIn', $registrationId), $backTo, $sheetAt, static fn (): string => self::UNDONE);
    }

    /**
     * Mark a person a no-show at a meeting (`markRegistrationNoShow`).
     *
     * @param  Request  $request  The form.
     * @param  string  $registrationId  The registration.
     * @param  string  $meetingId  The meeting.
     * @param  string  $backTo  The page's address.
     * @param  ?string  $sheetAt  The person's sheet, where a refusal of a press there goes back to; null for none.
     */
    public function markNoShow(Request $request, string $registrationId, string $meetingId, string $backTo, ?string $sheetAt = null): RedirectResponse
    {
        return $this->after($request, $this->api->markRegistrationNoShow($registrationId, $meetingId), 'markRegistrationNoShow', self::form('noShow', $registrationId), $backTo, $sheetAt,
            static fn (Registrant $marked): string => self::markedLine($marked->person->name, self::MARK_NO_SHOW, true));
    }

    /**
     * Undo a no-show at a meeting (`clearRegistrationNoShow`).
     *
     * @param  Request  $request  The form.
     * @param  string  $registrationId  The registration.
     * @param  string  $meetingId  The meeting.
     * @param  string  $backTo  The page's address.
     * @param  ?string  $sheetAt  The person's sheet, where a refusal of a press there goes back to; null for none.
     */
    public function clearNoShow(Request $request, string $registrationId, string $meetingId, string $backTo, ?string $sheetAt = null): RedirectResponse
    {
        return $this->after($request, $this->api->clearRegistrationNoShow($registrationId, $meetingId), 'clearRegistrationNoShow', self::form('noShow', $registrationId), $backTo, $sheetAt,
            static fn (Registrant $cleared): string => self::markedLine($cleared->person->name, self::MARK_NO_SHOW, false));
    }

    /**
     * Mark a person completed (`setRegistrationCompletion`). Sent from the form that names which
     * certifications they earned ({@see self::CERTIFICATIONS}), it sends the ones ticked; sent from the
     * row's own button, it sends none, so they earn every certification the class's course grants. A
     * refusal goes back to the form where it was sent from one.
     *
     * @param  Request  $request  The form.
     * @param  string  $registrationId  The registration.
     * @param  string  $backTo  The page's address.
     * @param  ?string  $formAt  The address of the form that names the certifications; null for none.
     */
    public function complete(Request $request, string $registrationId, string $backTo, ?string $formAt = null): RedirectResponse
    {
        $chosen = self::chosen($request);
        $answer = $this->api->setRegistrationCompletion($registrationId, new SetRegistrationCompletionRequest($chosen ?? Omitted::Field));

        if ($answer instanceof Refusal && $chosen !== null && $formAt !== null) {
            return $this->outcome->refused($request, $answer, 'setRegistrationCompletion', self::form('completion', $registrationId), $formAt);
        }

        return $this->after($request, $answer, 'setRegistrationCompletion', self::form('completion', $registrationId), $backTo, null,
            static fn (Registrant $marked): string => self::markedLine($marked->person->name, self::MARK_COMPLETED, true));
    }

    /**
     * Check ID: record that the person's ID was checked on the document type the form names
     * (`recordRegistrationIdentityCheck`), with the form's idempotency key, then, where the form carries
     * a photo, keep it as their orientation photo (`setRegistrationOrientationPhoto`). Done, back to the
     * roster, whose row then says so. A refusal of the check goes back to its form; a refusal of the photo,
     * once the check is recorded, goes back to the photo's form, which holds the photo alone.
     *
     * @param  Request  $request  The form, with the photo where one was given.
     * @param  string  $registrationId  The registration.
     * @param  string  $backTo  The roster's address.
     * @param  string  $formAt  The address of the Check ID form.
     * @param  string  $photoAt  The address of the photo's form.
     */
    public function checkIdentity(Request $request, string $registrationId, string $backTo, string $formAt, string $photoAt): RedirectResponse
    {
        $photo = self::photo($request);
        $type = IdentityDocumentType::tryFrom(FormInput::text($request, self::DOCUMENT_TYPE));
        $operation = 'recordRegistrationIdentityCheck';
        $recorded = $type === null
            ? self::noDocumentType()
            : $this->api->recordRegistrationIdentityCheck($registrationId, new RecordRegistrationIdentityCheckRequest($type), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($recorded instanceof Refusal) {
            return $this->outcome->refused($request, $recorded, $operation, self::form('identityCheck', $registrationId), $formAt);
        }
        if ($photo === '') {
            return new RedirectResponse($backTo, 303);
        }

        return $this->keepPhoto($request, $registrationId, $photo, $backTo, $photoAt);
    }

    /**
     * Photo: keep the picture the form carries as the person's orientation photo, in place of the one
     * they had (`setRegistrationOrientationPhoto`). Its bytes go as they came, an empty field as nothing,
     * and the server refuses what it does not take, in its own words, on the form.
     *
     * @param  Request  $request  The form, with the photo.
     * @param  string  $registrationId  The registration.
     * @param  string  $backTo  The roster's address.
     * @param  string  $formAt  The address of the photo's form.
     */
    public function setOrientationPhoto(Request $request, string $registrationId, string $backTo, string $formAt): RedirectResponse
    {
        return $this->keepPhoto($request, $registrationId, self::photo($request), $backTo, $formAt);
    }

    /**
     * Undo Completed (`clearRegistrationCompletion`).
     *
     * @param  Request  $request  The form.
     * @param  string  $registrationId  The registration.
     * @param  string  $backTo  The page's address.
     */
    public function clearCompletion(Request $request, string $registrationId, string $backTo): RedirectResponse
    {
        return $this->after($request, $this->api->clearRegistrationCompletion($registrationId), 'clearRegistrationCompletion', self::form('completion', $registrationId), $backTo, null,
            static fn (Registrant $cleared): string => self::markedLine($cleared->person->name, self::MARK_COMPLETED, false));
    }

    /**
     * Submit the event's attendance (`submitEventAttendance`), with the form's idempotency key: once
     * done, to the page given for it, with the sentence given; a refusal goes back to the roster.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $backTo  The roster's address.
     * @param  string  $doneTo  Where the browser goes once it is submitted.
     * @param  ?string  $done  What that page says once; null for a page whose own line says it is submitted.
     */
    public function submit(Request $request, string $eventId, string $backTo, string $doneTo, ?string $done = self::SUBMITTED): RedirectResponse
    {
        $answer = $this->api->submitEventAttendance($eventId, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($answer instanceof Refusal) {
            return $this->outcome->refused($request, $answer, 'submitEventAttendance', self::SUBMIT_FORM, $backTo);
        }

        return $done === null ? new RedirectResponse($doneTo, 303) : $this->outcome->done($request, $doneTo, $done);
    }

    /**
     * Back to the page: with the refusal where there is one, which goes back to the person's sheet where
     * the form was sent from it; otherwise with what was done, in the words the answer gives.
     *
     * @param  Request  $request  The form.
     * @param  object|true  $answer  The operation's answer: a refusal, or what it did.
     * @param  string  $operation  The operation, for the log.
     * @param  string  $form  The form's name.
     * @param  string  $backTo  The page's address.
     * @param  ?string  $sheetAt  The person's sheet; null for none.
     * @param  ?\Closure(mixed): string  $done  What the page says once it is done, from the answer; null for nothing.
     */
    private function after(Request $request, object|true $answer, string $operation, string $form, string $backTo, ?string $sheetAt = null, ?\Closure $done = null): RedirectResponse
    {
        if ($answer instanceof Refusal) {
            $fromSheet = $sheetAt !== null && FormInput::sent($request, self::FROM_SHEET) === '1';

            return $this->outcome->refused($request, $answer, $operation, $form, $fromSheet ? $sheetAt : $backTo);
        }

        return $done === null ? new RedirectResponse($backTo, 303) : $this->outcome->done($request, $backTo, $done($answer));
    }

    /**
     * Keep the orientation photo, and back to the roster; or back to the photo's form with the refusal.
     *
     * @param  Request  $request  The form, its file taken off.
     * @param  string  $registrationId  The registration.
     * @param  string  $photo  The picture's bytes.
     * @param  string  $backTo  The roster's address.
     * @param  string  $formAt  The address of the photo's form.
     */
    private function keepPhoto(Request $request, string $registrationId, string $photo, string $backTo, string $formAt): RedirectResponse
    {
        $kept = $this->api->setRegistrationOrientationPhoto($registrationId, $photo);
        if ($kept instanceof Refusal) {
            return $this->outcome->refused($request, $kept, 'setRegistrationOrientationPhoto', self::form('orientationPhoto', $registrationId), $formAt);
        }

        return new RedirectResponse($backTo, 303);
    }

    /**
     * The photo's bytes the form carries, empty where it carries none whole; the file is taken off the
     * request, so nothing flashed back after a refusal holds it.
     *
     * @param  Request  $request  The form.
     */
    private static function photo(Request $request): string
    {
        $file = $request->files->get(self::PHOTO);
        $bytes = $file instanceof UploadedFile && $file->isValid() ? $file->getContent() : '';
        $request->files->replace([]);

        return $bytes;
    }

    /**
     * The Check ID form named no document type the server knows, which its choice always names.
     */
    private static function noDocumentType(): Refusal
    {
        return new Refusal(new RefusalError(RefusalCode::Malformed->value, 'Choose the type of document you checked.', 'The ID check form carried no document type of the catalogue.', [], null, null, null, null, null, null, null, null, null, null, null));
    }

    /**
     * The panel's line for a check-in made: accepted, or a warning while the waiver waits.
     *
     * @param  EventCheckIn  $checkIn  The check-in.
     * @return array{string, ScanTone}
     */
    private static function accepted(EventCheckIn $checkIn): array
    {
        return self::acceptedLine($checkIn->person->name, $checkIn->checkedInAt === null);
    }

    /**
     * The panel's line for a person checked in by a scan: accepted, or a warning while the waiver waits.
     * The practice class draws it with a made-up name.
     *
     * @param  string  $name  The person's name.
     * @param  bool  $waiting  Whether they arrived and wait on the waiver.
     * @return array{string, ScanTone}
     */
    public static function acceptedLine(string $name, bool $waiting): array
    {
        return $waiting ? [$name.' has arrived. They can\'t be checked in until they sign the waiver.', ScanTone::Warning] : [$name.' is checked in.', ScanTone::Accepted];
    }

    /**
     * The panel's line for a person scanned who was checked in already, at the time it says.
     *
     * @param  string  $name  The person's name.
     * @param  \DateTimeImmutable  $at  When they were checked in.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function alreadyLine(string $name, \DateTimeImmutable $at, \DateTimeZone $zone): string
    {
        return $name.' was already checked in at '.$at->setTimezone($zone)->format('g:i A').'.';
    }

    /**
     * The panel's line for a scan refused: a warning where the person is checked in already or where the
     * server may have taken it, and otherwise the server's words, refused.
     *
     * @param  Refusal  $refusal  The refusal.
     * @return array{string, ScanTone}
     */
    private function refused(Refusal $refusal): array
    {
        $shown = $this->refusals->forPerson($refusal, 'checkInRegistration');
        $code = $shown->knownCode();
        if (in_array($code, self::UNSURE, true)) {
            return [self::MAY_HAVE_GONE_THROUGH, ScanTone::Warning];
        }
        if ($code === RefusalCode::TooEarly) {
            return [$shown->message, ScanTone::Warning];
        }
        if ($code === RefusalCode::AlreadyCheckedIn) {
            $at = $refusal->error->checkIn?->checkedInAt;
            $name = $refusal->error->checkIn?->person->name;

            return [$at === null || $name === null ? $shown->message : self::alreadyLine($name, $at, $this->organization->zone()), ScanTone::Warning];
        }

        return [$shown->message, ScanTone::Refused];
    }

    /**
     * The certifications ticked as earned, where the form that names them sent this.
     *
     * @param  Request  $request  The form.
     * @return ?list<string> Null where no such form was sent.
     */
    private static function chosen(Request $request): ?array
    {
        if (! array_key_exists(self::CERTIFICATIONS, $request->request->all())) {
            return null;
        }

        return array_values(array_filter(FormInput::values($request, self::CERTIFICATIONS), static fn (string $id): bool => $id !== ''));
    }

    /**
     * A count as the form sends it: a whole number, or left out for anything else.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field.
     */
    private static function count(Request $request, string $field): int|Omitted
    {
        $sent = FormInput::sent($request, $field);

        return $sent !== null && preg_match('/^\d{1,4}$/', $sent) === 1 ? (int) $sent : Omitted::Field;
    }

    /**
     * A mark as the form sends it: `1` sets it, `0` clears it, and anything else leaves it out.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field.
     */
    private static function mark(Request $request, string $field): bool|Omitted
    {
        return match (FormInput::sent($request, $field)) {
            '1' => true,
            '0' => false,
            default => Omitted::Field,
        };
    }
}
