<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\Sessions\AreaRepository;
use App\Contracts\SettingsReader;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Sessions\SessionPlaceType;
use App\Http\Resources\Documents\DocumentSummary;
use App\Models\Certifications\Certification;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\PricingLevelChangeCharge;
use App\Models\Registrations\Registration;
use App\Models\Sessions\PricingLevel;
use App\Models\Sessions\Session;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Agreements\GuardiansOfSignAgainDue;
use App\Services\Agreements\SignerOfSignAgainDue;
use App\Services\Documents\AttachedDocumentResources;
use App\Services\Programs\ProgramCertifications;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\Payments\ChargeFailureWords;
use App\Support\Registrations\RegistrationSettings;
use App\Support\System\SystemSettings;

/**
 * The notices of registrations for events (docs/design.md MSG-2, EVT-3, EVT-29): a registration
 * confirmed, which says when and where, and for an online event carries its link, which nobody but the
 * people registered and the admins is given; and a registration canceled because its payment did not go
 * through; and a registration that rested on an earlier session whose attendance was submitted without its
 * person's completion, which says until when they have to register for another session of the granting program,
 * with the classes open to take, and that the registration is canceled then otherwise; and such a
 * registration the system canceled, which says why and what its cancellation policy gave back (CERT-5).
 * Each goes to the person registered, or to the guardian who registered them, but the last two, which go
 * to the person it is about and, while they are under 18, to each of their guardians of today, as a notice
 * about a person turning an age goes, never to whoever made the registration because they made it. Each is sent by a
 * job the part pushes in the transaction that caused it, so a change rolled back tells nobody, and checks
 * when it is sent that its reason still holds. Neither may be switched off, as each is about the person's
 * own registration (NTF-3). The notifier sends nothing twice for one cause.
 *
 * The confirmation names, one line each with a link to its page, the documents the class's program carries
 * that the person registered reads (CNT-7), and nothing where it carries none.
 *
 * The confirmation of a seat priced as a nonmember's carries its session pass (EVT-33), issued in the worker
 * that sends it, as a secret value: a send tried again issues one more, and the one sent before keeps
 * working. The confirmation of a registration an admin made carries the link to the button that proves
 * the address it went to, as a purchase's confirmation does (EVT-4, EVT-34), made in the worker too. A
 * wording that leaves either out still carries it, at its end.
 *
 * The confirmation also says what is still to sign before the class (AGR-5, NTF-4), as the one decider,
 * {@see RegistrationChecks::toSign()}, names it for the person registered when the notice is sent: one line
 * each with the link to sign it, drawn for a recipient who can sign it. The person registered is given
 * their own signing page, and a guardian of today of a person under 18 the child's; anyone else who
 * registered them is given no lines, so nobody is told what another adult has or has not signed. Where
 * nothing is left, or the recipient is given no lines, the confirmation reads as it did before the lines
 * were added, with no paragraph in their place. A wording that leaves the lines out still carries them, at
 * its end. Where the confirmation went to such a registrant and anything is left, and while the setting
 * `sessionSignRemindersEnabled` is on, `events.stillToSign` goes from the same job to the person registered,
 * or, while they are under 18, to each of their guardians of today, with their own links.
 *
 * A set time before a class, the setting `sessionSignReminderSeconds` before it starts, a
 * person registered who still has something to sign is reminded of it, `events.signReminder`, by the job
 * the registrations part schedules ({@see SignReminders}), while the setting `sessionSignRemindersEnabled` is
 * on: the person themself with their own links, or, while they are under 18, each of their guardians of
 * today with the child's page, and nobody else. What is left is read again when it is sent, and nothing
 * goes where nothing is left. It goes once for a registration and the start of its session, and may
 * not be switched off, as the confirmation may not (NTF-3).
 */
final readonly class RegistrationNotices
{
    /** A registration confirmed. */
    public const string REGISTERED = 'events.registered';

    /** A registration canceled because its payment did not go through. */
    public const string NOT_PAID = 'events.registrationNotPaid';

    /** The session of a registration moved by the organization after it was published. */
    public const string CHANGED = 'events.registrationChanged';

    /** A registration canceled because the organization canceled its session. */
    public const string CANCELED = 'events.registrationCanceled';

    /**
     * A registration an admin or an instructor changed to another pricing level (EVT-44). Its cause is who
     * changed it, by public id, then what makes the change its own, after a full stop.
     */
    public const string LEVEL_CHANGED = 'events.pricingLevelChanged';

    /**
     * A change of a registration to a dearer pricing level whose charge of the saved method failed or was
     * dropped (EVT-44): to the payer, saying why, and that the option has not changed and nothing is owed
     * for it, as the notice of a change of plan whose charge failed says it. Its cause is the change's
     * public id.
     */
    public const string LEVEL_CHANGE_FAILED = 'events.pricingLevelChangeFailed';

    /**
     * A registration that rested on an earlier session whose attendance was submitted without its person's
     * completion, while its window to register for another session of the granting program stands (CERT-5): it
     * says until when, the classes open to take, and that the registration is canceled then otherwise. Its
     * cause is the earlier registration's public id.
     */
    public const string NOT_EARNED = 'events.certificationNotEarned';

    /**
     * A registration the system canceled because the class it needed first was not passed (CERT-5): why, and
     * what its cancellation policy gave back. Its cause is the earlier registration's public id.
     */
    public const string NOT_PASSED_CANCELED = 'events.certificationNotEarnedCanceled';

    /**
     * What a person registered by someone else, who is neither them nor their guardian, still has to sign
     * for the class, with their own links (AGR-5). It goes with the confirmation, from its job, and is never
     * sent on its own.
     */
    public const string STILL_TO_SIGN = 'events.stillToSign';

    /**
     * What a person registered still has to sign, a set time before the class (AGR-5), to them or, while
     * they are under 18, to each of their guardians of today. It is sent by the reminders' job alone
     * ({@see sendSignReminder()}), and never by {@see send()}.
     */
    public const string SIGN_REMINDER = 'events.signReminder';

    /** The parameter that names, one line each, the documents a class's program carries that the person registered reads. */
    public const string DOCUMENTS = 'documents';

    /** The parameter that names, one line each, what is still to sign before the class, with the link to sign it. */
    public const string TO_SIGN = 'toSign';

    /**
     * The parameter that tells an adult whom someone else registered who did, "{name} registered you. ", in
     * their own copy of the confirmation alone, and empty in every other (EVT-3).
     */
    public const string REGISTERED_BY = 'registeredBy';

    /** The line before what is still to sign. */
    public const string TO_SIGN_WORDS = 'Still to sign before the class:';

    /** The made-up lines of what is still to sign that a preview and a test send carry. */
    public const string TO_SIGN_SAMPLE = self::TO_SIGN_WORDS."\nLiability release: https://members.example.org/portal/agreements/Wq3Lz8Nt/versions/1?event=Pn7Ks2Rv";

    /** What comes before the lines in the confirmation, which opens their paragraph only where there are lines. */
    private const string TO_SIGN_PARAGRAPH = "\n\n";

    /** The path of a session's page on the frontend, before its id. */
    private const string EVENT_PAGE_PATH = FrontendPaths::SESSION;

    /** How a moment is said in a notice. */
    private const string MOMENT_WORDS = 'l j F \a\t g:i a';

    /** The path of a document's page on the frontend, before its id. */
    private const string DOCUMENT_PAGE_PATH = FrontendPaths::PORTAL_DOCUMENT;

    /** The parameter of the sentence that carries the link to the button that proves the address. */
    public const string CONFIRM = 'confirm';

    /** The sentence before that link. */
    public const string CONFIRM_WORDS = 'To show this address is yours, open this link and press the button there:';

    /**
     * The sentence of a move's notice to a person whose cancel now gives back everything until the start
     * (EVT-8): one who was in the session when it moved. A person who registered after the move is told the
     * new time and nothing of a refund, and so is one whose registration cost nothing.
     */
    public const string FULL_REFUND_WORDS = 'If that no longer suits, the registration can be canceled for a full refund until it starts.';

    /** Every key, in the catalogue's order. */
    private const array KEYS = [self::REGISTERED, self::NOT_PAID, self::CHANGED, self::CANCELED, self::NOT_EARNED, self::NOT_PASSED_CANCELED, self::STILL_TO_SIGN, self::SIGN_REMINDER, self::LEVEL_CHANGED, self::LEVEL_CHANGE_FAILED];

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['pass' => SessionPassSentences::SAMPLE, 'confirm' => self::CONFIRM_WORDS.' https://members.example.org'.RegistrationLinks::CONFIRM_ADDRESS_PATH.'?secret=sample', 'name' => 'Sample Person', 'organization' => 'Organization name', 'event' => 'Sample class', 'person' => 'Sample Person', 'when' => 'Saturday 4 May at 6:00 pm', 'where' => 'Room one', 'reason' => 'The instructor is ill', 'refund' => 'Everything paid for it, $25.00, is being refunded to the card it was paid with.', 'fullRefund' => self::FULL_REFUND_WORDS, 'earlier' => 'Shop safety', 'earlierDay' => 'Saturday 27 April', 'certification' => 'Shop safety', 'program' => 'Shop safety', 'deadline' => 'Sunday 28 April at 6:00 pm', 'classes' => 'Shop safety, Wednesday 1 May at 6:00 pm: https://members.example.org/sessions/Hq4Wz7Lm', 'because' => 'No other class of Shop safety was registered for in time.', 'givenBack' => 'By its cancellation policy, $25.00 is being refunded to the card it was paid with.', 'withIt' => 'The registration for Router basics, which needed it, was canceled with it. By its cancellation policy, $10.00 is being refunded to the card it was paid with.', 'documents' => 'Laser safety rules: https://members.example.org/portal/documents/h4Tq9ZsL', 'toSign' => self::TO_SIGN_SAMPLE, 'registrant' => 'Sample Registrant', 'level' => 'With a kit to take home', 'changedBy' => 'Sample Instructor', 'why' => 'The card was declined.'];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  RegistrationReader  $reader  The registration as it stands when the notice is sent.
     * @param  SessionRepository  $sessions  Its session's rules and areas.
     * @param  AreaRepository  $areas  Its session's area.
     * @param  SessionDays  $days  The organization's time of a session.
     * @param  SettingsReader  $settings  The organization's name.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  Registrations  $registrations  The refund a cancel ordered.
     * @param  SessionPassSentences  $passes  The session pass a confirmation of a seat priced as a nonmember's carries.
     * @param  RegistrationLinks  $links  The link to the button a confirmation of an admin's registration carries.
     * @param  CertificationsOnTheWay  $onItsWay  The certifications a registration still needs that an earlier session did not give.
     * @param  GuardianshipRepository  $guardianships  The guardians of today of a person under 18.
     * @param  RegistrationTermsReader  $terms  Whether a cancel of a registration now gives back everything until its session starts.
     * @param  RefundsNotMade  $refundsNotMade  What of a registration canceled with its session could not be refunded, and why.
     * @param  AttachedDocumentResources  $documents  The documents a class's program carries that the person registered reads.
     * @param  RegistrationChecks  $checks  What the person registered still has to sign.
     * @param  AgreementSignatures  $signatures  Whether the person registered signs as a person under 18.
     * @param  PrerequisiteWindows  $windows  The window a registration whose prerequisite class was not passed has to register for another, and why one was canceled.
     * @param  ProgramCertifications  $programCertifications  What a canceled registration's program needed of the earlier session.
     */
    public function __construct(
        private Notifier $notifier,
        private RegistrationReader $reader,
        private SessionRepository $sessions,
        private AreaRepository $areas,
        private SessionDays $days,
        private SettingsReader $settings,
        private FrontendHome $frontendHome,
        private Registrations $registrations,
        private SessionPassSentences $passes,
        private RegistrationLinks $links,
        private CertificationsOnTheWay $onItsWay,
        private GuardianshipRepository $guardianships,
        private RegistrationTermsReader $terms,
        private RefundsNotMade $refundsNotMade,
        private AttachedDocumentResources $documents,
        private RegistrationChecks $checks,
        private AgreementSignatures $signatures,
        private PrerequisiteWindows $windows,
        private ProgramCertifications $programCertifications,
    ) {}

    /**
     * Each, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::REGISTERED, 'You are registered for {event}',
                "Hello {name}. {registeredBy}The registration of {person} for {event} with {organization} is confirmed. It starts {when}, at {where}. {pass} {confirm}{toSign}\n\n{documents}", [SessionPassSentences::PARAMETER, self::CONFIRM], [self::TO_SIGN], samples: [self::TO_SIGN => self::TO_SIGN_PARAGRAPH.self::TO_SIGN_SAMPLE, self::REGISTERED_BY => 'Sample Registrant registered you. ']),
            self::entry(self::NOT_PAID, 'Your registration for {event} was canceled',
                'Hello {name}. The payment for the registration of {person} for {event} with {organization} did not go through, so the registration was canceled and its seat released. Check your saved card, then register again if seats are left.'),
            self::entry(self::CHANGED, '{event} has moved',
                'Hello {name}. {event} with {organization}, which {person} is registered for, has moved. The reason given: {reason}. It now starts {when}, at {where}. {fullRefund}'),
            self::entry(self::CANCELED, '{event} was canceled',
                'Hello {name}. {event} with {organization} was canceled. The reason given: {reason}. The registration of {person} is canceled. {refund}'),
            self::entry(self::NOT_EARNED, '{event} needs {certification}',
                "Hello {name}. The attendance of {earlier} with {organization}, on {earlierDay}, was submitted, and {person} did not complete it. The registration of {person} for {event}, which starts {when}, needs {certification}. You have until {deadline} to register for another class of {program} that ends before it starts:\n\n{classes}\n\nIf none is registered for by then, the registration for {event} will be canceled on {deadline}, and refunded by its cancellation policy."),
            self::entry(self::NOT_PASSED_CANCELED, 'Your registration for {event} was canceled',
                'Hello {name}. The registration of {person} for {event} with {organization}, which was to start {when}, is canceled, because it needs {certification} and {person} did not complete {earlier}. {because} {givenBack} {withIt}'),
            self::entry(self::STILL_TO_SIGN, 'Still to sign for {event}',
                "Hello {name}. {registrant} registered {person} for {event} with {organization}. It starts {when}, at {where}.\n\n{toSign}", carried: [self::TO_SIGN]),
            self::entry(self::SIGN_REMINDER, 'Still to sign before {event}',
                "Hello {name}. {event} with {organization} starts {when}, at {where}. Something still needs to be signed for {person}.\n\n{toSign}", carried: [self::TO_SIGN], handedAgainOnSchedule: true),
            self::entry(self::LEVEL_CHANGED, 'Your option for {event} was changed',
                'Hello {name}. {changedBy} changed the option of the registration of {person} for {event} with {organization} to {level}. It starts {when}, at {where}. What it cost or gave back is on your billing.'),
            self::entry(self::LEVEL_CHANGE_FAILED, 'Your option for {event} has not changed',
                'Hello {name}. The payment to change the option of the registration of {person} for {event} with {organization} to {level} did not go through. {why} The option has not changed, and nothing is owed for it.'),
        ];
    }

    /**
     * Send one notice about a registration, where its reason still holds.
     *
     * @param  string  $key  One of the keys sent on their own: `events.stillToSign` goes with the
     *                       confirmation, and `events.signReminder` from {@see sendSignReminder()}.
     * @param  string  $registrationId  The registration's public id.
     * @param  ?string  $cause  What caused it, where one registration can be told of it more than once; null otherwise.
     * @return bool Whether it was handed to the notifier: false for a registration gone, and one that no
     *              longer stands as the notice says.
     *
     * @throws \LogicException For a key that is not one of them.
     */
    public function send(string $key, string $registrationId, ?string $cause = null): bool
    {
        if (! in_array($key, self::KEYS, true) || $key === self::STILL_TO_SIGN || $key === self::SIGN_REMINDER) {
            throw new \LogicException("The registrations send no notice {$key}.");
        }
        $registration = $this->reader->find($registrationId);
        $earlier = ($key === self::NOT_EARNED || $key === self::NOT_PASSED_CANCELED) && $cause !== null ? $this->reader->find($cause) : null;
        $missed = $key === self::NOT_EARNED && $registration !== null && $earlier !== null ? $this->onItsWay->missedBy($registration, $earlier) : [];
        // The window is told only while it stands: a registration with none is canceled at once, and told so then.
        $window = $missed !== [] ? ($this->windows->of([$registration])[$registration->id] ?? null) : null;
        $failed = $key === self::LEVEL_CHANGE_FAILED && $registration !== null && $cause !== null ? $this->failedChange($registration, $cause) : null;
        $holds = $registration !== null && match ($key) {
            self::REGISTERED => $registration->canceled_at === null && $registration->confirmed_at !== null,
            self::CHANGED, self::LEVEL_CHANGED => $registration->canceled_at === null,
            self::LEVEL_CHANGE_FAILED => $registration->canceled_at === null && $failed !== null,
            self::NOT_EARNED => $window !== null && $window->due === null,
            self::NOT_PASSED_CANCELED => $earlier !== null && $registration->canceled_at !== null && $registration->canceled_by_person_id === null && $registration->canceled_by_integration_key_id === null && $registration->cancel_reason === Registrations::PREREQUISITE_NOT_PASSED,
            default => $registration->canceled_at !== null,
        };
        if ($registration === null || ! $holds) {
            return false;
        }
        $session = Session::query()->whereKey($registration->session_id)->firstOrFail();
        $person = Person::query()->whereKey($registration->person_id)->first();
        if ($person === null) {
            return false;
        }
        $to = $registration->reason === null && $registration->registered_by_person_id !== $registration->person_id
            ? Person::query()->whereKey($registration->registered_by_person_id)->first() ?? $person
            : $person;
        // An adult whom someone else of their household registered is sent the confirmation too, with
        // their own links and their session pass, and whoever registered them is told nothing of what they
        // have signed (EVT-3, AGR-5).
        $adultByAnother = $key === self::REGISTERED && $to->id !== $person->id && ! $this->signsAsUnder18($person);
        $told = match (true) {
            $failed !== null => [$failed['payer']],
            $key === self::NOT_EARNED, $key === self::NOT_PASSED_CANCELED => [$person, ...$this->guardianships->getGuardians($person)],
            $adultByAnother => [$to, $person],
            default => [$to],
        };
        $parameters = $this->getSessionDetails($session);
        if ($key === self::CHANGED || $key === self::CANCELED) {
            $parameters['reason'] = rtrim((string) ($key === self::CANCELED ? $session->cancel_reason : $session->move_reason), '.');
        }
        if ($key === self::CANCELED) {
            $parameters['refund'] = $this->refundWords($registration, $cause);
        }
        if ($key === self::LEVEL_CHANGED) {
            $changer = $cause === null || str_starts_with($cause, '.') ? null : Person::query()->where('public_id', explode('.', $cause)[0])->first();
            $parameters['changedBy'] = $changer->display_name ?? 'An admin';
            $parameters['level'] = (string) (PricingLevel::query()->whereKey($registration->pricing_level_id)->value('name') ?? 'another option');
        }
        if ($failed !== null) {
            $parameters['level'] = (string) (PricingLevel::query()->whereKey($failed['change']->to_pricing_level_id)->value('name') ?? 'another option');
            $parameters['why'] = ChargeFailureWords::of($failed['charge']);
        }
        $left = [];
        $guardians = [];
        if ($key === self::REGISTERED) {
            $parameters[self::DOCUMENTS] = $this->documentLines($session, $person);
            // What is left is read once for the notice, and drawn for each recipient who can sign it.
            $left = $this->checks->toSign($session, $person);
            $guardians = $left === [] ? [] : $this->guardianships->getGuardians($person);
        }
        if ($key === self::CHANGED) {
            // A registration that cost nothing is told nothing of a refund.
            $parameters['fullRefund'] = $this->reader->linesOf($registration) !== [] && $this->terms->of([$registration], [$session->id => $session])[$registration->id]->everythingUntilStart() ? self::FULL_REFUND_WORDS : '';
        }
        if ($earlier !== null && $window !== null) {
            $earlierSession = Session::query()->whereKey($earlier->session_id)->firstOrFail();
            $parameters['earlier'] = $this->sessions->rulesOf($earlierSession)->title;
            $parameters['earlierDay'] = $this->days->local($earlierSession->starts_at)->format('l j F');
            $parameters['certification'] = self::listed(array_map(static fn (Certification $certification): string => $certification->name, $missed));
            $parameters['program'] = $this->programNames($missed);
            $parameters['deadline'] = $this->days->local($window->endsAt)->format(self::MOMENT_WORDS);
            $parameters['classes'] = $this->classLines($window->sessions);
        }
        if ($key === self::NOT_PASSED_CANCELED && $earlier !== null) {
            $parameters = [...$parameters, ...$this->canceledWords($registration, $session, $earlier)];
        }
        $secrets = $key === self::REGISTERED ? [SessionPassSentences::PARAMETER => $this->passes->issued([$registration]), self::CONFIRM => $this->confirmWords($registration)] : [];
        foreach ($told as $each) {
            $named = ['name' => $each->display_name, 'person' => $each->id === $person->id ? 'you' : $person->display_name, ...$parameters];
            $given = $secrets;
            if ($key === self::REGISTERED) {
                // What is still to sign is drawn for each recipient who can sign it, and opens a paragraph
                // of its own only where there are some lines, so the wording reads as before where there are none.
                $lines = $this->toSignLines($session, $person, $left, $each, $guardians);
                $named[self::TO_SIGN] = $lines === '' ? '' : self::TO_SIGN_PARAGRAPH.$lines;
                $named[self::REGISTERED_BY] = $adultByAnother && $each->id === $person->id ? $to->display_name.' registered you. ' : '';
                // The session pass and the link that confirms an address go in the registered adult's own copy alone.
                $given = $adultByAnother && $each->id !== $person->id ? array_fill_keys(array_keys($secrets), '') : $secrets;
            }
            $this->notifier->send($key, new NotificationTarget(Recipient::person($each), $named, $given), $key.'.'.$registration->public_id.($cause === null ? '' : '.'.$cause));
        }
        if ($left !== [] && $to->id !== $person->id && ! $adultByAnother && ! self::among($to, $guardians) && $this->settings->boolean(RegistrationSettings::SIGN_REMINDERS_ENABLED)) {
            $this->sendStillToSign($registration, $session, $person, $to, $left, $guardians, $parameters);
        }

        return true;
    }

    /**
     * Remind the person registered of what they still have to sign before the class, with their own links,
     * or, while they are under 18, each of their guardians of today with the child's page, where the
     * registration still stands, is confirmed, its event is not canceled and has not
     * started, and anything is left, read now. Under 18 is read as the agreements part reads it. Its origin
     * is the registration and its session's start, as Unix seconds, so it goes once, and once more
     * only where the session is moved to a new start. Which registrations are due is {@see SignReminders}'s.
     *
     * @param  string  $registrationId  The registration's public id.
     * @return bool Whether it was handed to the notifier: false for a registration gone or canceled, one of an
     *              session canceled or started, and one whose person has nothing left to sign.
     *
     * @throws MessageNotYetSent When a transport could not take it now: the next run hands it over again.
     */
    public function sendSignReminder(string $registrationId): bool
    {
        $registration = $this->reader->find($registrationId);
        if ($registration === null || $registration->canceled_at !== null || $registration->confirmed_at === null) {
            return false;
        }
        $session = Session::query()->whereKey($registration->session_id)->first();
        $person = Person::query()->whereKey($registration->person_id)->first();
        if ($session === null || $session->canceled_at !== null || $session->starts_at <= $this->days->now() || $person === null) {
            return false;
        }
        $left = $this->checks->toSign($session, $person);
        if ($left === []) {
            return false;
        }
        $under18 = in_array(AgreementSigner::Guardian, $this->signatures->signersOfEach([$person], $this->days->now())[$person->id] ?? [], true);
        $guardians = $under18 ? $this->guardianships->getGuardians($person) : [];
        $details = $this->getSessionDetails($session);
        $origin = self::SIGN_REMINDER.'.'.$registration->public_id.'.'.$session->starts_at->getTimestamp();
        foreach ($under18 ? $guardians : [$person] as $each) {
            $named = ['name' => $each->display_name, 'person' => $each->id === $person->id ? 'you' : $person->display_name, ...$details, self::TO_SIGN => $this->toSignLines($session, $person, $left, $each, $guardians)];
            $this->notifier->send(self::SIGN_REMINDER, new NotificationTarget(Recipient::person($each), $named), $origin);
        }

        return true;
    }

    /**
     * What is still to sign before a class, for one recipient who can sign it, one line each, "{title}:
     * {link}", after the line {@see TO_SIGN_WORDS}: the person registered is given their own signing page,
     * which comes back to the event, and a guardian of today of a person under 18 the child's page, since the
     * guardian signs for the child (AGR-8). Empty where nothing is left, and for any other recipient, so
     * nobody is told what another adult has or has not signed.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  The person registered.
     * @param  list<array{documentId: string, versionNumber: int, title: string}>  $left  What the person registered still has to sign, as {@see RegistrationChecks::toSign()} names it.
     * @param  Person  $recipient  Who the lines are for.
     * @param  list<Person>  $guardians  The guardians of today of the person registered, as {@see GuardianshipRepository::getGuardians()} answers them.
     */
    public function toSignLines(Session $session, Person $person, array $left, Person $recipient, array $guardians): string
    {
        if ($left === []) {
            return '';
        }
        $frontend = FrontendLinks::of($this->frontendHome);
        $link = match (true) {
            $recipient->id === $person->id => static fn (array $one): string => $frontend->to(SignerOfSignAgainDue::SIGN_PATH.$one['documentId'].'/versions/'.$one['versionNumber'], ['event' => $session->public_id]),
            self::among($recipient, $guardians) => static fn (array $one): string => $frontend->to(GuardiansOfSignAgainDue::CHILD_PATH.$person->public_id.'/agreements/'.$one['documentId'].'/versions/'.$one['versionNumber']),
            default => null,
        };
        if ($link === null) {
            return '';
        }

        return implode("\n", [self::TO_SIGN_WORDS, ...array_map(static fn (array $one): string => $one['title'].': '.$link($one), $left)]);
    }

    /**
     * Send the person registered their own links, or, while they are under 18, each of their guardians of
     * today the child's, where someone else registered them and anything is left to sign. Under 18 is read
     * as the agreements part reads it: the parts an agreement takes for them.
     *
     * @param  Registration  $registration  The registration.
     * @param  Session  $session  Its session.
     * @param  Person  $person  The person registered.
     * @param  Person  $registrant  Who registered them, who was sent the confirmation.
     * @param  non-empty-list<array{documentId: string, versionNumber: int, title: string}>  $left  What the person registered still has to sign.
     * @param  list<Person>  $guardians  Their guardians of today.
     * @param  array<string, string>  $parameters  The confirmation's facts of the session.
     */
    private function sendStillToSign(Registration $registration, Session $session, Person $person, Person $registrant, array $left, array $guardians, array $parameters): void
    {
        $under18 = in_array(AgreementSigner::Guardian, $this->signatures->signersOfEach([$person], $this->days->now())[$person->id] ?? [], true);
        $details = array_intersect_key($parameters, array_flip(['organization', 'event', 'when', 'where']));
        foreach ($under18 ? $guardians : [$person] as $each) {
            $named = ['name' => $each->display_name, 'registrant' => $registrant->display_name, 'person' => $each->id === $person->id ? 'you' : $person->display_name, ...$details, self::TO_SIGN => $this->toSignLines($session, $person, $left, $each, $guardians)];
            $this->notifier->send(self::STILL_TO_SIGN, new NotificationTarget(Recipient::person($each), $named), self::STILL_TO_SIGN.'.'.$registration->public_id);
        }
    }

    /**
     * Whether a person signs as a person under 18, as the agreements part reads it now: a guardian of
     * theirs signs for them (AGR-8).
     *
     * @param  Person  $person  The person registered.
     */
    private function signsAsUnder18(Person $person): bool
    {
        return in_array(AgreementSigner::Guardian, $this->signatures->signersOfEach([$person], $this->days->now())[$person->id] ?? [], true);
    }

    /**
     * Whether a person is one of some people.
     *
     * @param  Person  $person  The person.
     * @param  list<Person>  $people  The people.
     */
    private static function among(Person $person, array $people): bool
    {
        foreach ($people as $one) {
            if ($one->id === $person->id) {
                return true;
            }
        }

        return false;
    }

    /**
     * The facts of a session a notice about it says: the organization, the session's title, when it starts
     * and where it is, in words.
     *
     * @param  Session  $session  The session.
     * @return array{organization: string, event: string, when: string, where: string}
     */
    public function getSessionDetails(Session $session): array
    {
        return [
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'event' => $this->sessions->rulesOf($session)->title,
            'when' => $this->days->local($session->starts_at)->format('l j F \a\t g:i a'),
            'where' => $this->where($session),
        ];
    }

    /**
     * The documents a class's program carries that the person registered reads, one line each, "{title}: {link}",
     * the link the document's page on the frontend (CNT-7); empty where there are none.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  The person registered.
     */
    private function documentLines(Session $session, Person $person): string
    {
        $frontend = FrontendLinks::of($this->frontendHome);

        return implode("\n", array_map(static fn (DocumentSummary $document): string => $document->title.': '.$frontend->to(self::DOCUMENT_PAGE_PATH.$document->id->value), $this->documents->ofProgramFor($session->program_id, $person)));
    }

    /**
     * The names of the programs that grant some certifications, as a sentence lists them.
     *
     * @param  non-empty-list<Certification>  $certifications  The certifications, each granted by a program.
     */
    private function programNames(array $certifications): string
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (Certification $certification): ?int => $certification->program_id, $certifications))));
        $names = array_values(array_map(strval(...), Program::query()->whereKey($keys)->orderBy('name')->pluck('name')->all()));

        return $names === [] ? 'the program that grants it' : self::listed($names);
    }

    /**
     * The classes open to take, one line each, "{title}, {start}: {link}", the link the session's page on
     * the frontend, or without it where no first-party frontend is registered.
     *
     * @param  list<Session>  $sessions  The classes.
     */
    private function classLines(array $sessions): string
    {
        $frontend = FrontendLinks::of($this->frontendHome);
        $rules = $this->sessions->rulesOfEach($sessions);
        $lines = [];
        foreach ($sessions as $session) {
            $when = $this->days->local($session->starts_at)->format(self::MOMENT_WORDS);
            $lines[] = $rules[$session->id]->title.', '.$when.($frontend->isSet() ? ': '.$frontend->to(self::EVENT_PAGE_PATH.$session->public_id) : '');
        }

        return implode("\n", $lines);
    }

    /**
     * What the notice of a registration the system canceled because the class it needed first was not
     * passed says of it: the earlier session, what it needed of it, why it was canceled, and what its
     * cancellation policy gave back.
     *
     * @param  Registration  $registration  The later registration, canceled.
     * @param  Session  $session  Its class.
     * @param  Registration  $earlier  The earlier registration not completed.
     * @return array{earlier: string, certification: string, because: string, givenBack: string, withIt: string}
     */
    private function canceledWords(Registration $registration, Session $session, Registration $earlier): array
    {
        $earlierSession = Session::query()->whereKey($earlier->session_id)->firstOrFail();
        $needed = $this->programCertifications->requiredOf([$session->program_id])[$session->program_id] ?? [];
        $granted = array_values(array_filter($needed, static fn (Certification $certification): bool => $certification->program_id !== null && $certification->program_id === $earlierSession->program_id));
        $submittedAt = $earlierSession->attendance_submitted_at?->toDateTimeImmutable() ?? $this->days->now();
        $canceledAt = $registration->canceled_at?->toDateTimeImmutable() ?? $this->days->now();
        $reason = $this->windows->reasonOf($submittedAt, $session->starts_at->toDateTimeImmutable(), $canceledAt);
        $title = $this->sessions->rulesOf($session)->title;
        $withIt = [];
        $chain = $registration->canceled_at === null ? [] : Registration::query()->where('person_id', $registration->person_id)
            ->whereKeyNot($registration->id)
            ->where('canceled_at', $registration->canceled_at)
            ->where('cancel_reason', Registrations::CANCELED_WITH_EARLIER)
            ->whereNull('canceled_by_person_id')->whereNull('canceled_by_integration_key_id')
            ->orderBy('id')->get()->all();
        foreach ($chain as $one) {
            $oneSession = Session::query()->whereKey($one->session_id)->firstOrFail();
            $withIt[] = 'The registration for '.$this->sessions->rulesOf($oneSession)->title.', which needed it, was canceled with it. '.$this->givenBackWords($one);
        }

        return [
            'earlier' => $this->sessions->rulesOf($earlierSession)->title,
            'certification' => $granted === [] ? 'what that class grants' : self::listed(array_map(static fn (Certification $certification): string => $certification->name, $granted)),
            'because' => $reason->words($granted === [] ? 'it' : $this->programNames($granted), $title),
            'givenBack' => $this->givenBackWords($registration),
            'withIt' => implode(' ', $withIt),
        ];
    }

    /**
     * What a registration's cancel gave back by its cancellation policy, in a sentence: the refund to the card,
     * what became credit, both, or nothing; and that nothing was paid where it cost nothing.
     *
     * @param  Registration  $registration  The registration, canceled.
     */
    private function givenBackWords(Registration $registration): string
    {
        $lines = $this->reader->linesOf($registration);
        if ($lines === []) {
            return 'Nothing was paid for it, so there is nothing to refund.';
        }
        $refund = $this->registrations->givenBackOf($registration);
        $credits = Credit::query()->whereIn('given_back_of_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $lines))->get(['amount', 'currency'])->all();
        $credit = $credits === [] ? null : new Money(array_sum(array_map(static fn (Credit $one): int => $one->amount, $credits)), $credits[0]->currency);

        return match (true) {
            $refund !== null && $credit !== null => 'By its cancellation policy, '.LedgerAmounts::words($refund).' is being refunded to the card it was paid with, and '.LedgerAmounts::words($credit).' is added to your credit, to spend at once.',
            $refund !== null => 'By its cancellation policy, '.LedgerAmounts::words($refund).' is being refunded to the card it was paid with.',
            $credit !== null => 'By its cancellation policy, '.LedgerAmounts::words($credit).' is added to your credit, to spend at once.',
            default => 'By its cancellation policy, nothing is given back.',
        };
    }

    /**
     * Names as a sentence lists them: one, two joined by "and", or more with commas.
     *
     * @param  non-empty-list<string>  $names  The names.
     */
    private static function listed(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? $last : implode(', ', $names).' and '.$last;
    }

    /**
     * The sentence with the link to the button that proves the address, for a registration an admin made
     * whose address is not proven yet; empty for any other, and where no link can be made.
     *
     * @param  Registration  $registration  The registration.
     */
    private function confirmWords(Registration $registration): string
    {
        $link = $registration->reason === null || $registration->purchase_id !== null || $registration->address_confirmed_at !== null ? null : $this->links->confirmAddressLink($registration);

        return $link === null ? '' : self::CONFIRM_WORDS.' '.$link;
    }

    /**
     * What the cancels of a registration give back in all, as one sentence; or, for one its person had
     * canceled before the session was, what the session's cancel gave back now, as the rest of what was paid
     * where something went back before it (EVT-8). Where what was paid could not be refunded to the card,
     * or not all of it, it says what the treasurer will refund, and why: a dispute open, a payment made
     * outside this site, or a refund the payment company could not make.
     *
     * @param  Registration  $registration  The registration.
     * @param  ?string  $cause  The public id of the refund the session's cancel gave a registration canceled before it; null otherwise.
     */
    private function refundWords(Registration $registration, ?string $cause): string
    {
        $refund = $this->registrations->givenBackOf($registration);
        $now = $cause === null ? null : RefundOrder::query()->where('public_id', $cause)->first();
        if ($now instanceof RefundOrder) {
            $amount = new Money($now->amount, $now->currency);

            return $refund !== null && $refund->amount > $now->amount
                ? 'It was canceled already, and the rest of what was paid for it, '.LedgerAmounts::words($amount).', is being refunded to the card it was paid with.'
                : 'It was canceled already, and what was paid for it, '.LedgerAmounts::words($amount).', is being refunded to the card it was paid with.';
        }

        $owing = $this->refundsNotMade->owing($registration);
        if ($owing !== null) {
            $owed = LedgerAmounts::words($owing['owed']);

            return match (true) {
                $refund !== null => LedgerAmounts::words($refund).' of what was paid for it is being refunded to the card it was paid with. The rest, '.$owed.', could not be refunded yet. The treasurer has been told and will refund it.',
                $owing['disputed'] => 'What was paid for it, '.$owed.', is disputed with the bank of the card it was paid with. It comes back through the dispute, or the treasurer refunds it once the dispute is closed.',
                $owing['paidExternally'] => 'What was paid for it, '.$owed.', was not paid online, so the treasurer will refund it to you.',
                default => 'What was paid for it, '.$owed.', could not be refunded to the card it was paid with yet. The treasurer has been told and will refund it.',
            };
        }

        return $refund === null
            ? 'Nothing was paid for it, so there is nothing to refund.'
            : 'What was paid for it, '.LedgerAmounts::words($refund).', is being refunded to the card it was paid with.';
    }

    /**
     * Where a session is, in words: its calendar place's area's name, the first area it books,
     * an online session's link, or the words of a place elsewhere.
     *
     * @param  Session  $session  The session.
     */
    private function where(Session $session): string
    {
        $areaKey = $this->sessions->firstAreasOf([$session])[$session->id] ?? null;

        return match ($session->place_type) {
            SessionPlaceType::Area => $areaKey === null ? 'a place still to be set' : ($this->areas->getByKeys([$areaKey])[$areaKey]->name ?? 'a place still to be set'),
            SessionPlaceType::Online => $session->online_link === null ? 'online, by a link still to be sent' : 'online, at '.$session->online_link,
            SessionPlaceType::Elsewhere => $session->place_words ?? 'a place still to be set',
            null => 'a place still to be set',
        };
    }

    /**
     * The change of a registration to a dearer level whose charge failed or was dropped, with its charge and
     * the payer of its invoice, where the registration did not take that level; null where the change is not
     * the registration's, its charge did not fail, or the registration holds the level all the same.
     *
     * @param  Registration  $registration  The registration.
     * @param  string  $changeId  The change's public id.
     * @return ?array{change: PricingLevelChangeCharge, charge: Charge, payer: Person}
     */
    private function failedChange(Registration $registration, string $changeId): ?array
    {
        $change = PricingLevelChangeCharge::query()->where('public_id', $changeId)->where('registration_id', $registration->id)->first();
        $charge = $change?->charge_id === null ? null : Charge::query()->whereKey($change->charge_id)->first();
        if ($change === null || $charge === null || ! in_array($charge->state, [PaymentsChargeState::Failed, PaymentsChargeState::Dropped], true)
            || $registration->pricing_level_id === $change->to_pricing_level_id) {
            return null;
        }
        $payerKey = Invoice::query()->whereKey($change->invoice_id)->value('payer_person_id');
        $payer = is_int($payerKey) ? Person::query()->whereKey($payerKey)->first() : null;

        return $payer === null ? null : ['change' => $change, 'charge' => $charge, 'payer' => $payer];
    }

    /**
     * One notice to the person registered or their guardian, by email or a direct chat message.
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its words.
     * @param  list<string>  $secret  The parameters that are secret, each carried by a wording that leaves it out.
     * @param  list<string>  $carried  The plain parameters carried, as the secret ones are, by a wording that leaves them out.
     * @param  array<string, string>  $samples  The made-up values of its own, in place of the shared ones.
     * @param  bool  $handedAgainOnSchedule  Whether a scheduled run hands the same cause over again, so a message that waits is never given up by its age.
     */
    private static function entry(string $key, string $subject, string $body, array $secret = [], array $carried = [], array $samples = [], bool $handedAgainOnSchedule = false): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::ClassesAndEvents,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key([...self::SAMPLES, ...$samples], array_flip($named[1])),
            secretParameters: $secret,
            alwaysCarried: [...$secret, ...$carried],
            handedAgainOnSchedule: $handedAgainOnSchedule,
        );
    }
}
