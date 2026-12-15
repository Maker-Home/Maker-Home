<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\ActivityType;
use App\ApiClient\LedgerPaymentMethod;
use App\ApiClient\Money;
use App\ApiClient\PersonActivityLine;
use App\ApiClient\Relationship;
use App\Services\Admin\CurrentPerson;
use App\Support\Portal\NoticeWords;

/**
 * What the Activity section of a person's page says of each line of their activity (docs/design.md ADM-2):
 * each type's word, each line's sentence from its type, its `what` and its facts, and the link to its
 * record. A fact the server did not give leaves its part of the sentence out; a type or a value this
 * frontend has no words for is said in general words, never raw. A tool session says how long it ran, or
 * since when it is open (ACC-9). A link is drawn only where the admin's
 * page of the record exists and the caller holds the permission that page reads it with. It reads
 * nothing: the lines and what the caller may see of them are the server's.
 */
final readonly class ActivityWords
{
    /** The word of a type the frontend has no word for. */
    public const string OTHER = 'Other';

    /** What a scan says of where it happened when the line names no tool and no area. */
    public const string NO_PLACE = 'a reader';

    /** What a tool session says of its tool when the line names none. */
    public const string NO_TOOL = 'a tool';

    /** How a time of day reads, as "2:04 PM". */
    private const string TIME = 'g:i A';

    /** Each type's word, by its value, as the types' links name them. */
    private const array TYPES = [
        'scan' => 'Scans',
        'toolSession' => 'Tool sessions',
        'message' => 'Messages',
        'invoice' => 'Invoices',
        'payment' => 'Payments',
        'membership' => 'Membership',
        'agreement' => 'Agreements',
        'change' => 'Changes',
        'certification' => 'Certifications',
        'registration' => 'Registrations',
        'violation' => 'Violations',
    ];

    /** A message's channel in words, as the person's Messages card says it. */
    private const array CHANNELS = [
        'email' => 'Email',
        'chatDirectMessage' => 'Chat message',
        'chatChannel' => 'Chat channel',
        'text' => 'Text message',
    ];

    /** A message's status in words, as the person's Messages card says it. */
    private const array STATUSES = [
        'waiting' => 'Waiting',
        'complained' => 'Marked as spam',
        'failed' => 'Failed',
    ];

    /**
     * A changed field in words, as the Details section of the person's page names it, by the first part of its name. A
     * field with no words here, as a moment the record keeps or an id, is not named.
     */
    private const array FIELDS = [
        'displayName' => 'Display name',
        'legalName' => 'Legal name',
        'postal' => 'Address',
        'dateOfBirth' => 'Date of birth',
        'statedAge' => 'Date of birth',
        'emergencyContact' => 'Emergency contact',
    ];

    /**
     * A type's word, as the types' links name it; "Other" for one this frontend has no word for.
     *
     * @param  ActivityType|string  $type  The type, as a case of the client's enum or as the text the API sent.
     */
    public static function type(ActivityType|string $type): string
    {
        return self::TYPES[self::value($type)] ?? self::OTHER;
    }

    /**
     * What the page says of a type whose lines the server held back until the caller confirms it is them.
     *
     * @param  ActivityType|string  $type  The type, as a case of the client's enum or as the text the API sent.
     */
    public static function waiting(ActivityType|string $type): string
    {
        return match (self::value($type)) {
            'scan' => 'Scans at doors and machines are shown once you confirm it is you.',
            'toolSession' => 'Tool sessions are shown once you confirm it is you.',
            default => 'Lines of the type '.self::type($type).' are shown once you confirm it is you.',
        };
    }

    /**
     * A line's sentence.
     *
     * @param  PersonActivityLine  $line  The line, as the API gave it.
     * @param  \DateTimeZone  $zone  The organization's time zone, which a time of day in the sentence is in.
     */
    public static function sentence(PersonActivityLine $line, \DateTimeZone $zone): string
    {
        $facts = $line->details;

        $sentence = match (self::value($line->type)) {
            'scan' => self::scan($line),
            'toolSession' => self::toolSession($line, $zone),
            'message' => self::message($line->what, $facts),
            'invoice' => self::invoice($line->what, $facts),
            'payment' => self::payment($line->what, $facts),
            'membership' => self::membership($line->what, $facts),
            'agreement' => self::agreement($line->what, $facts),
            'change' => self::change($line),
            'certification' => self::certification($line->what, $facts),
            'registration' => self::registration($line->what, $facts),
            'violation' => self::violation($line->what, $facts),
            default => null,
        };

        return $sentence ?? self::type($line->type).': something this page cannot describe yet.';
    }

    /**
     * The link to a line's record, where the admin's page of it exists, with the read its page makes and
     * what the caller is to the record, so a link the caller may not follow is drawn disabled with the
     * kit's words, never left out.
     *
     * @param  PersonActivityLine  $line  The line.
     * @param  CurrentPerson  $caller  What the caller may do.
     * @return ?array{route: string, parameters: array<string, string>, label: string, operation: string, relationships: list<Relationship>} The page's route and its parameters, which the view makes the address from, the link's words, the read the page makes, and what the caller is to the record; null where there is no page.
     */
    public static function link(PersonActivityLine $line, CurrentPerson $caller): ?array
    {
        $facts = $line->details;
        $type = self::value($line->type);
        if ($type === 'invoice' && $line->what === 'raised') {
            return ['route' => 'admin.invoices.show', 'parameters' => ['invoiceId' => $line->recordId], 'label' => 'View invoice', 'operation' => 'readInvoice', 'relationships' => []];
        }
        $paymentId = $type !== 'payment' ? null : match ($line->what) {
            'received' => $line->recordId,
            'refunded' => self::fact($facts, 'paymentId'),
            default => null,
        };
        if ($paymentId !== null) {
            return ['route' => 'admin.payments.show', 'parameters' => ['paymentId' => $paymentId], 'label' => 'View payment', 'operation' => 'readPayment', 'relationships' => []];
        }
        $toolId = self::fact($facts, 'toolId');
        if ($type === 'toolSession' && $toolId !== null) {
            return ['route' => 'admin.tools.show', 'parameters' => ['placeId' => $toolId], 'label' => 'View tool', 'operation' => 'readTool', 'relationships' => []];
        }
        $sessionId = self::fact($facts, 'sessionId');
        if ($type === 'registration' && $sessionId !== null) {
            return ['route' => 'admin.sessions.show', 'parameters' => ['sessionId' => $sessionId], 'label' => 'View session', 'operation' => 'readSession', 'relationships' => []];
        }
        $certificationId = self::fact($facts, 'certificationId');
        if ($type === 'certification' && $certificationId !== null) {
            return ['route' => 'admin.certifications.show', 'parameters' => ['certificationId' => $certificationId], 'label' => 'View certification', 'operation' => 'readCertification', 'relationships' => []];
        }
        if ($type === 'violation') {
            return ['route' => 'admin.violations.show', 'parameters' => ['violationId' => $line->recordId], 'label' => 'View violation', 'operation' => 'readViolation', 'relationships' => []];
        }
        $byPersonId = self::fact($facts, 'byPersonId');
        if ($type === 'change' && $byPersonId !== null && self::fact($facts, 'by') !== null) {
            return ['route' => 'admin.people.show', 'parameters' => ['personId' => $byPersonId], 'label' => 'View person', 'operation' => 'readPerson', 'relationships' => $caller->mayCall('readPerson') ? [] : $caller->relationshipsTo($byPersonId)];
        }

        return null;
    }

    /**
     * A scan's sentence: let in, with the type of credential, turned away, with the reason, or a session
     * ended by the holder's scan off, with how long it ran, at the tool or the area, or at "a reader" where
     * the line names neither.
     *
     * @param  PersonActivityLine  $line  The line.
     */
    private static function scan(PersonActivityLine $line): ?string
    {
        $facts = $line->details;
        $at = self::fact($facts, 'tool') ?? self::fact($facts, 'area') ?? self::NO_PLACE;
        $credential = AccessRecordWords::credentialType(self::fact($facts, 'credentialType'));
        $reason = AccessRecordWords::reason(self::fact($facts, 'reason'));
        $length = self::sessionLength(self::fact($facts, 'seconds'));
        $length = $length === null ? null : lcfirst($length);

        return match ($line->what) {
            'allowed' => 'Let in at '.$at.($credential === '' ? '' : ' with '.lcfirst($credential)).'.',
            'refused' => 'Turned away at '.$at.($reason === '' ? '' : ': '.$reason).'.',
            'sessionEnded' => 'Ended a session at '.$at.($length === null ? '' : ' ('.$length.')').'.',
            default => null,
        };
    }

    /**
     * A tool session's sentence: "Used Laser engraver for 1 h 12 min" (or "for under 1 min") for one that
     * ended, or "Using Laser engraver since 2:04 PM" for one open, from the line's moment in the organization's time zone; "a
     * tool" where the line names none, and no length where it gives none.
     *
     * @param  PersonActivityLine  $line  The line.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    private static function toolSession(PersonActivityLine $line, \DateTimeZone $zone): ?string
    {
        $facts = $line->details;
        $tool = self::fact($facts, 'tool') ?? self::NO_TOOL;
        $length = self::sessionLength(self::fact($facts, 'seconds'));
        $length = $length === null ? null : lcfirst($length);

        return match ($line->what) {
            'ended' => 'Used '.$tool.($length === null ? '' : ' for '.$length).'.',
            'open' => 'Using '.$tool.' since '.$line->at->setTimezone($zone)->format(self::TIME).'.',
            default => null,
        };
    }

    /**
     * How long a session ran, as the tool's page says it ({@see ToolSessionWords::length()}); null where
     * the line gives no length.
     *
     * @param  ?string  $seconds  The length in whole seconds, as the line gives it.
     */
    private static function sessionLength(?string $seconds): ?string
    {
        return $seconds === null || ! ctype_digit($seconds) ? null : ToolSessionWords::length((int) $seconds);
    }

    /**
     * A message's sentence: its notification, or "Broadcast" where it names none, its channel and its status,
     * and "Test." after it for a test.
     *
     * @param  string  $what  What happened.
     * @param  array<string, string>  $facts  The line's facts.
     */
    private static function message(string $what, array $facts): ?string
    {
        if ($what !== 'sent') {
            return null;
        }
        $key = self::fact($facts, 'notificationKey');
        $channel = self::fact($facts, 'channel');
        $status = self::fact($facts, 'status');
        $sentence = ($key === null ? 'Broadcast' : NoticeWords::name($key))
            .($channel === null ? '' : ', by '.lcfirst(self::CHANNELS[$channel] ?? Words::of($channel)))
            .($status === null ? '' : ': '.(self::STATUSES[$status] ?? Words::of($status)))
            .'.';

        return self::fact($facts, 'test') === 'true' ? $sentence.' Test.' : $sentence;
    }

    /**
     * An invoice's sentence.
     *
     * @param  string  $what  What happened.
     * @param  array<string, string>  $facts  The line's facts.
     */
    private static function invoice(string $what, array $facts): ?string
    {
        return $what === 'raised'
            ? 'Invoice'.self::part(' ', self::fact($facts, 'reference')).' raised'.self::part(' for ', self::money($facts, 'total')).'.'
            : null;
    }

    /**
     * A payment's sentence, or a refund's.
     *
     * @param  string  $what  What happened.
     * @param  array<string, string>  $facts  The line's facts.
     */
    private static function payment(string $what, array $facts): ?string
    {
        $method = self::fact($facts, 'method');

        return match ($what) {
            'received' => 'Payment'.self::part(' ', self::fact($facts, 'reference')).self::part(' of ', self::money($facts, 'amount')).' received'
                .self::part(' by ', $method === null ? null : lcfirst(MoneyWords::method(LedgerPaymentMethod::tryFrom($method) ?? $method))).'.',
            'refunded' => 'Refund'.self::part(' of ', self::money($facts, 'amount')).self::part(' on payment ', self::fact($facts, 'paymentReference')).'.',
            default => null,
        };
    }

    /**
     * A membership's sentence.
     *
     * @param  string  $what  What happened.
     * @param  array<string, string>  $facts  The line's facts.
     */
    private static function membership(string $what, array $facts): ?string
    {
        $plan = self::part(': ', self::fact($facts, 'plan'));

        return match ($what) {
            'started' => 'Membership started'.$plan.'.',
            'planChanged' => 'Plan changed'.self::part(' from ', self::fact($facts, 'fromPlan')).self::part(' to ', self::fact($facts, 'toPlan')).'.',
            'canceled' => 'Membership canceled'.$plan.'.',
            'ended' => 'Membership ended'.$plan.'.',
            'lapsed' => 'Membership lapsed'.$plan.'.',
            'suspended' => 'Suspended.',
            'reinstated' => 'Reinstated.',
            default => null,
        };
    }

    /**
     * An agreement's sentence: who signed, the agreement and its version, and that it no longer counts
     * where it was voided.
     *
     * @param  string  $what  What happened.
     * @param  array<string, string>  $facts  The line's facts.
     */
    private static function agreement(string $what, array $facts): ?string
    {
        if ($what !== 'signed') {
            return null;
        }
        $signed = self::part(' ', self::fact($facts, 'agreement')).self::part(', version ', self::fact($facts, 'version')).'.';
        $sentence = self::fact($facts, 'signer') === 'guardian' ? 'A parent or guardian signed'.$signed : 'Signed'.$signed;

        return self::fact($facts, 'voided') === 'true' ? $sentence.' It no longer counts.' : $sentence;
    }

    /**
     * A change's sentence: who made it, where the line names them or names only a key, and the fields
     * changed.
     *
     * @param  PersonActivityLine  $line  The line.
     */
    private static function change(PersonActivityLine $line): ?string
    {
        $facts = $line->details;
        $by = self::fact($facts, 'by');
        $by = $by !== null ? ' by '.$by : ($line->byKey !== null && self::fact($facts, 'byPersonId') === null ? ' by an integration key' : '');

        return match ($line->what) {
            'created' => 'Record created'.$by.'.',
            'changed' => 'Record changed'.$by.self::part(': ', self::fields(self::fact($facts, 'fields'))).'.',
            'merged' => 'Another record was merged into this one'.$by.'.',
            default => null,
        };
    }

    /**
     * A certification's sentence.
     *
     * @param  string  $what  What happened.
     * @param  array<string, string>  $facts  The line's facts.
     */
    private static function certification(string $what, array $facts): ?string
    {
        $certification = self::fact($facts, 'certification');

        return match ($what) {
            'granted' => 'Certified'.self::part(' on ', $certification).'.',
            'renewed' => 'Certification renewed'.self::part(': ', $certification).'.',
            'revoked' => 'Certification revoked'.self::part(': ', $certification).'.',
            default => null,
        };
    }

    /**
     * A registration's sentence.
     *
     * @param  string  $what  What happened.
     * @param  array<string, string>  $facts  The line's facts.
     */
    private static function registration(string $what, array $facts): ?string
    {
        $session = self::fact($facts, 'event');

        return match ($what) {
            'registered' => 'Registered'.self::part(' for ', $session).'.',
            'canceled' => 'Registration canceled'.self::part(': ', $session).'.',
            'attended' => 'Checked in'.self::part(' at ', $session).'.',
            'completed' => 'Completed'.self::part(' ', $session).'.',
            'missed' => 'Missed'.self::part(' ', $session).'.',
            default => null,
        };
    }

    /**
     * A violation's sentence (VIO-7): recorded or withdrawn, with its type.
     *
     * @param  string  $what  What happened.
     * @param  array<string, string>  $facts  The line's facts.
     */
    private static function violation(string $what, array $facts): ?string
    {
        $type = self::fact($facts, 'violationType');

        return match ($what) {
            'recorded' => 'Violation recorded'.self::part(': ', $type).'.',
            'withdrawn' => 'Violation withdrawn'.self::part(': ', $type).'.',
            default => null,
        };
    }

    /**
     * The fields changed in words, each named once, in the order the line names them; only those this
     * page has words for, and null where none is left.
     *
     * @param  ?string  $fields  The fields' names, with a comma between, as the line gives them.
     */
    private static function fields(?string $fields): ?string
    {
        if ($fields === null) {
            return null;
        }
        $words = [];
        foreach (explode(',', $fields) as $field) {
            $field = trim($field);
            if ($field === '') {
                continue;
            }
            $word = null;
            foreach (self::FIELDS as $start => $named) {
                if ($field === $start || str_starts_with($field, $start)) {
                    $word = $named;
                    break;
                }
            }
            if ($word !== null) {
                $words[$word] = $word;
            }
        }

        return $words === [] ? null : implode(', ', array_map(lcfirst(...), array_values($words)));
    }

    /**
     * An amount of the line's as money reads, in the line's currency.
     *
     * @param  array<string, string>  $facts  The line's facts.
     * @param  string  $name  The fact that holds the amount in minor units.
     */
    private static function money(array $facts, string $name): ?string
    {
        $amount = self::fact($facts, $name);
        $currency = self::fact($facts, 'currency');
        if ($amount === null || $currency === null || preg_match('/^-?\d+$/', $amount) !== 1) {
            return null;
        }

        return MoneyWords::money(new Money((int) $amount, $currency));
    }

    /**
     * A part of a sentence with its value, or nothing where the value was not given.
     *
     * @param  string  $before  What leads into the value.
     * @param  ?string  $value  The value.
     */
    private static function part(string $before, ?string $value): string
    {
        return $value === null ? '' : $before.$value;
    }

    /**
     * A fact of the line's; null where the line does not give it, or gives it empty.
     *
     * @param  array<string, string>  $facts  The line's facts.
     * @param  string  $name  The fact's name.
     */
    private static function fact(array $facts, string $name): ?string
    {
        $value = $facts[$name] ?? null;

        return $value === null || $value === '' ? null : $value;
    }

    /**
     * A value of one of the contract's lists as its text.
     *
     * @param  \BackedEnum|string  $value  The value, as a case of the client's enum or as the text the API sent.
     */
    private static function value(\BackedEnum|string $value): string
    {
        return $value instanceof \BackedEnum ? (string) $value->value : $value;
    }
}
