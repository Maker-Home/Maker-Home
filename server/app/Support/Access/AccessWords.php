<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Services\Access\AccessDecision;

/**
 * The words a reader shows for an answer of {@see AccessDecision} (docs/design.md ACC-3, ACC-8, PAY-23):
 * the one place they are written. They are read by whoever stands at the door, so they are plain words,
 * and a refusal says nothing of who the person is. An allowed answer's first line is the person's display
 * name, never split into a first and a last name: white space within it made one space, shown whole where
 * it fits a line, otherwise cut between whole characters as a person reads them and ended with `…`, and
 * `Welcome` for a name with no word in it; its second says to go ahead, that the payment is overdue, or, at the first accepted scan of a
 * newly enrolled phone, that it is: the phone's notice comes first, since it is told once and a payment
 * overdue is told at every scan. A refusal at a place out of service
 * says so, with the reason given with the mark as its second line, cut to fit. A class pass shown before
 * its window says when the next opens, on the organization's clock: the time alone that day, the day of
 * the week and the time within six days, and the month, the day and the time beyond. A member at a place
 * their plan does not include is told to ask about plans; one outside the hours is told when it next opens
 * for them, worded as a pass's next window is, or to ask an admin where it opens for them on none of the
 * next 7 days. Each line is at most
 * {@see LONGEST} characters. A certification not held says so, or, where an area on the way marks it as
 * required, says its own name and ` needed` where that fits; and then `Take ` and the course that grants
 * it where that fits, otherwise the certification's name cut to fit; none held of an area's says so with
 * the area's name cut to fit; one expired says so, and then `Take ` and its refresher course where that
 * fits, otherwise to renew it. An allowed answer for a holder who is due says the certification expires
 * soon. The waiver not signed says to sign it on the phone, and one not set up to ask an admin; an age
 * the place does not let in says from what age it does, or to ask an admin where no age does or the date of
 * birth is missing; a guardian not present says the guardian scans first, or to ask an admin where none is
 * on record. A tool in use says so, naming nobody, and to try again later. A plugin's rule that refused
 * says the person is not allowed now, and one that could not answer that it can't check now, each to ask
 * an admin, and neither says the rule's code or words, which are for the log. A scan that ends a session at a
 * tool, answered `sessionEnded` and never allowed, says the session ended, and how long it ran: hours and
 * minutes, minutes alone below an hour, and under a minute below one, so it is worded by
 * {@see sessionEnded()} alone, which knows the length. It decides nothing: it words what the decider
 * answered.
 */
final readonly class AccessWords
{
    /** The most characters a line holds. */
    public const int LONGEST = 20;

    /** The second line of an answer that allows, with nothing more to say. */
    private const string GO_AHEAD = 'Go ahead';

    /** The first line of an answer that allows a person whose name holds no word. */
    private const string NO_NAME = 'Welcome';

    /** The mark that ends a name cut to fit a line. */
    private const string MORE = '…';

    /**
     * The two lines of an answer.
     *
     * @param  AccessAnswer  $answer  The decider's answer.
     * @param  string  $name  The display name of the person it is about; read only when it allows.
     * @param  string  $outOfServiceReason  The reason given with the mark of the place; read only for a refusal that it is out of service.
     * @param  ?AccessNotice  $credentialNotice  What using the credential also tells, read only when it allows; null for nothing.
     * @param  ?\DateTimeImmutable  $now  The moment of the check on the organization's clock, read only for a
     *                                    pass refused before its next window and a member refused for the
     *                                    hours with when the place opens; null where there is none.
     *
     * @throws \LogicException For a pass refused before its next window, or a member refused for the hours
     *                         with when the place opens, with no moment of the check, and for
     *                         a scan off, worded with its length by {@see sessionEnded()}.
     */
    public static function of(AccessAnswer $answer, string $name, string $outOfServiceReason = '', ?AccessNotice $credentialNotice = null, ?\DateTimeImmutable $now = null): AccessLines
    {
        if (! $answer->allowed) {
            return self::refusal($answer->reason(), $outOfServiceReason, $answer->opensAt, $now, $answer->eventCanceled, $answer->shortfalls[0] ?? null, $answer->waiverNotSetUp, $answer->birthDateMissing, $answer->oldEnoughFrom, $answer->noGuardianOnRecord || $answer->noReaderToScan, $answer->registrationRefunded);
        }

        return new AccessLines(self::shortName($name), match ($credentialNotice ?? $answer->notice) {
            AccessNotice::PaymentOverdue => 'Payment overdue',
            AccessNotice::NewPhoneEnrolled => 'New phone enrolled',
            AccessNotice::CertificationExpiresSoon => 'Cert expires soon',
            null => self::GO_AHEAD,
        });
    }

    /**
     * The two lines of a scan that ended a session at a tool: that it ended, and how long it ran.
     *
     * @param  int  $seconds  How long it ran, in seconds, from 0.
     */
    public static function sessionEnded(int $seconds): AccessLines
    {
        return new AccessLines('Session ended', self::length($seconds));
    }

    /**
     * How long a session ran, as a reader shows it: `1 h 12 min`, `12 min`, or `Under 1 min` below a
     * minute, the minutes counted whole.
     *
     * @param  int  $seconds  How long it ran, in seconds, from 0.
     */
    public static function length(int $seconds): string
    {
        $minutes = intdiv(max(0, $seconds), 60);
        if ($minutes === 0) {
            return 'Under 1 min';
        }
        $hours = intdiv($minutes, 60);

        return $hours === 0 ? "{$minutes} min" : $hours.' h '.($minutes % 60).' min';
    }

    /**
     * The two lines of a refusal, by its reason.
     *
     * @param  AccessReason  $reason  The reason a reader shows.
     * @param  string  $outOfServiceReason  The reason given with the mark of the place, cut to fit a line; read only for `outOfService`.
     * @param  ?\DateTimeImmutable  $opensAt  When a pass's next window opens, read only for `passNotValidNow`,
     *                                        null where the last has closed; and when the place next opens for
     *                                        a member, read only for `outsideHours`, null where it opens on none
     *                                        of the next 7 days.
     * @param  ?\DateTimeImmutable  $now  The moment of the check on the organization's clock, read only with `$opensAt`.
     * @param  bool  $eventCanceled  Whether it is the class that was canceled, read only for `registrationCanceled`.
     * @param  ?CertificationShortfall  $shortfall  What lacks, read only for `certificationMissing` and
     *                                              `certificationExpired`; null where it is not known.
     * @param  bool  $waiverNotSetUp  Whether no agreement is set up as the waiver, read only for `agreementMissing`.
     * @param  bool  $birthDateMissing  Whether the date of birth is not on record, read only for `ageLimit`.
     * @param  ?int  $oldEnoughFrom  From what age the place lets people in, read only for `ageLimit`; null where it is not known.
     * @param  bool  $noGuardianOnRecord  Whether no guardian is on record, or there is nowhere for one to scan in, read only for `guardianRequired`.
     * @param  bool  $registrationRefunded  Whether everything paid for the registration went back, read only for `registrationCanceled` of a class not canceled.
     *
     * @throws \LogicException For the empty reason, which no refusal has; for a scan off, worded with its
     *                         length by {@see sessionEnded()}; and for a next window or an opening with no
     *                         moment of the check.
     */
    public static function refusal(AccessReason $reason, string $outOfServiceReason = '', ?\DateTimeImmutable $opensAt = null, ?\DateTimeImmutable $now = null, bool $eventCanceled = false, ?CertificationShortfall $shortfall = null, bool $waiverNotSetUp = false, bool $birthDateMissing = false, ?int $oldEnoughFrom = null, bool $noGuardianOnRecord = false, bool $registrationRefunded = false): AccessLines
    {
        $why = mb_substr(trim($outOfServiceReason), 0, self::LONGEST);

        return match ($reason) {
            AccessReason::CredentialUnknown => new AccessLines('Code not known', 'Ask for a new one'),
            AccessReason::BadgeExpired => new AccessLines('Code too old', 'Show the badge again'),
            AccessReason::BadgeReplayed => new AccessLines('Code already used', 'Wait for a new code'),
            AccessReason::EnrollmentRevoked => new AccessLines('Phone not enrolled', 'Set up phone again'),
            AccessReason::Suspended => new AccessLines('Access suspended', 'Ask an admin'),
            AccessReason::NoMembership => new AccessLines('No membership', 'Join to use this'),
            AccessReason::MembershipPending => new AccessLines('Not a member yet', 'Finish joining'),
            AccessReason::MembershipLapsed => new AccessLines('Dues not paid', 'Pay to use this'),
            AccessReason::PlanNotValidHere => new AccessLines('Not on your plan', 'Ask about plans'),
            AccessReason::OutsideHours => $opensAt === null
                ? new AccessLines('Outside hours', 'Ask an admin')
                : new AccessLines('Outside hours', self::from($opensAt, $now ?? throw new \LogicException('When the place opens is worded against the moment of the check.'))),
            AccessReason::KeyInDemonstration => new AccessLines('Demonstration only', 'Nobody is let in'),
            AccessReason::OutOfService => new AccessLines('Out of service', $why === '' ? 'Ask an admin' : $why),
            AccessReason::InUse => new AccessLines('In use', 'Try again later'),
            AccessReason::PassNotValidNow => $opensAt === null
                ? new AccessLines('Pass has ended', 'The class is over')
                : new AccessLines('Not valid yet', self::from($opensAt, $now ?? throw new \LogicException('The next window is worded against the moment of the check.'))),
            AccessReason::PassNotValidHere => new AccessLines('Not valid here', 'Ask your instructor'),
            AccessReason::RegistrationCanceled => new AccessLines('Pass not valid', match (true) {
                $eventCanceled => 'Class was canceled',
                $registrationRefunded => 'Seat was refunded',
                default => 'Seat was canceled',
            }),
            AccessReason::AddressNotConfirmed => new AccessLines('Email not confirmed', 'Use button in email'),
            AccessReason::InstructorNotPresent => new AccessLines('Not open yet', 'Wait for instructor'),
            AccessReason::AgreementMissing => $waiverNotSetUp ? new AccessLines('Waiver not set up', 'Ask an admin') : new AccessLines('Waiver not signed', 'Sign on your phone'),
            AccessReason::AgeLimit => $birthDateMissing
                ? new AccessLines('Birth date needed', 'Ask an admin')
                : new AccessLines('Not old enough', $oldEnoughFrom === null ? 'Ask an admin' : "Ages {$oldEnoughFrom} and up"),
            AccessReason::GuardianRequired => new AccessLines('Guardian needed', $noGuardianOnRecord ? 'Ask an admin' : 'Guardian scans first'),
            AccessReason::CertificationMissing => new AccessLines(self::needed($shortfall) ?? 'Not certified', self::missing($shortfall)),
            AccessReason::CertificationExpired => new AccessLines('Cert expired', self::take($shortfall?->certification?->refresherCourse?->name) ?? 'Renew to use this'),
            AccessReason::RuleDenied => new AccessLines('Not allowed now', 'Ask an admin'),
            AccessReason::RuleFailed => new AccessLines("Can't check now", 'Ask an admin'),
            AccessReason::SessionEnded => throw new \LogicException('A scan off is worded with how long the session ran, by sessionEnded().'),
            AccessReason::None => throw new \LogicException('A refusal always has a reason.'),
        };
    }

    /**
     * The first line of a certification not held that an area on the way marks as required: its own name and
     * ` needed`, where that fits a line; null for one a tool lists, for none held of an area's, and for a
     * name that does not fit.
     *
     * @param  ?CertificationShortfall  $shortfall  What lacks; null where it is not known.
     */
    private static function needed(?CertificationShortfall $shortfall): ?string
    {
        if ($shortfall?->reason !== AccessReason::CertificationMissing || $shortfall->certification === null || $shortfall->area === null) {
            return null;
        }
        $line = self::fold($shortfall->certification->name).' needed';

        return mb_strlen($line) <= self::LONGEST ? $line : null;
    }

    /**
     * The second line of a certification not held: `Take ` and the course that grants it where that fits,
     * otherwise its name; for none held of an area's, the area's name; each cut to fit.
     *
     * @param  ?CertificationShortfall  $shortfall  What lacks; null where it is not known.
     */
    private static function missing(?CertificationShortfall $shortfall): string
    {
        $certification = $shortfall?->certification;
        if ($certification !== null) {
            return self::take($certification->course?->name) ?? self::cut($certification->name);
        }
        $area = $shortfall?->area;

        return $area === null ? 'Ask an admin' : self::cut($area->name);
    }

    /**
     * `Take ` and a course's name, where that fits a line; null for no course, or one whose name does not fit.
     *
     * @param  ?string  $course  The course's name; null for none.
     */
    private static function take(?string $course): ?string
    {
        $line = $course === null ? null : 'Take '.self::fold($course);

        return $line !== null && mb_strlen($line) <= self::LONGEST ? $line : null;
    }

    /**
     * A name cut to fit a line.
     *
     * @param  string  $name  The name.
     */
    private static function cut(string $name): string
    {
        return mb_substr(self::fold($name), 0, self::LONGEST);
    }

    /**
     * When a window opens, on the clock of the moment of the check: `From 5:45 pm` that day, `From Sat 5:45 pm`
     * within six days, and `From Nov 21 5:45 pm` beyond.
     *
     * @param  \DateTimeImmutable  $opensAt  When it opens.
     * @param  \DateTimeImmutable  $now  The moment of the check, in the organization's time zone.
     */
    private static function from(\DateTimeImmutable $opensAt, \DateTimeImmutable $now): string
    {
        $local = $opensAt->setTimezone($now->getTimezone());
        $utc = new \DateTimeZone('UTC');
        $days = (int) (new \DateTimeImmutable($now->format('Y-m-d'), $utc))->diff(new \DateTimeImmutable($local->format('Y-m-d'), $utc))->format('%r%a');

        return 'From '.$local->format(match (true) {
            $days === 0 => 'g:i a',
            $days >= 1 && $days <= 6 => 'D g:i a',
            default => 'M j g:i a',
        });
    }

    /**
     * A display name as a reader shows it: trimmed, each run of white space or control characters made one
     * space, shown whole where it fits a line, otherwise the whole characters as a person reads them that fit
     * with the mark `…` after them, spaces before the mark removed; `Welcome` where nothing is left. It is
     * never split into a first and a last name, and no word of it is dropped or moved.
     *
     * @param  string  $name  The display name.
     */
    public static function shortName(string $name): string
    {
        $name = self::fold($name);
        if ($name === '') {
            return self::NO_NAME;
        }
        if (mb_strlen($name) <= self::LONGEST) {
            return $name;
        }
        preg_match_all('/\X/u', $name, $characters);
        $taken = '';
        foreach ($characters[0] as $character) {
            if (mb_strlen($taken.$character) + mb_strlen(self::MORE) > self::LONGEST) {
                break;
            }
            $taken .= $character;
        }

        return rtrim($taken, ' ').self::MORE;
    }

    /**
     * A name made fit for one line of a reader's screen: each run of white space or control characters made
     * one space, and trimmed, so that no line break or tab reaches the screen.
     *
     * @param  string  $name  The name.
     */
    private static function fold(string $name): string
    {
        return trim((string) preg_replace('/[\s\p{Z}\p{Cc}]+/u', ' ', $name));
    }
}
