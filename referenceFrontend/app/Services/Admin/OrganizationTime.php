<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\Organization;
use App\ApiClient\OrganizationLogo;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\UnexpectedAnswer;
use App\Contracts\PooledReader;
use App\Support\Api\ShownRefusal;

/**
 * The organization as every page shows it: its name, its logo, and its time zone, in which every moment is shown
 * and every moment a person types is read (docs/codingStandards.md, Database and data: times are stored
 * in UTC and shown in the organization's time zone; docs/design.md OPS-9). Both are settings the API
 * gives in readOrganization, read at most once a request. It is the one helper for moments on every
 * screen, and `<x-moment>` draws a moment through it.
 *
 * When readOrganization cannot be read, or names no zone this frontend knows, a moment is shown in UTC
 * and says so, and the name is the system's own. A moment a person typed is never read in UTC then: it
 * is refused, and the person tries again, since it would be hours off and nothing would say so.
 *
 * Where the clocks change, a local time is not always one moment. One in the hour the clocks skip does
 * not happen and is refused, never moved on silently. One in the hour the clocks repeat happens twice and
 * is read as the first; a form that shows a stored moment and is sent back unchanged keeps that moment
 * ({@see fromFieldKeeping()}), so saving it does not move it an hour.
 *
 * Every page asks for the organization in the request's pool before its controller runs
 * ({@see askForTheShell()}, App\Http\Middleware\AskShellReads), so it goes in the page's first round; a
 * page that reads several things at once may ask for it with them too ({@see ask()}). It is then read
 * from that call, and the header draws its logo as for one read alone.
 */
final class OrganizationTime implements PooledReader
{
    /** How a moment is shown: the day, the minute and the zone. */
    public const string SHOWN = 'j M Y, H:i T';

    /** How the day of a moment reads. */
    public const string DAY = 'j M Y';

    /** How a date-and-time field writes a moment. */
    public const string FIELD = 'Y-m-d\TH:i';

    /** What the pages call the organization when the API does not say. */
    public const string NO_NAME = 'MakerHome';

    /** What a page says where the organization's currency cannot be read. */
    public const string NO_CURRENCY = 'Amounts can\'t be shown now. Try again in a few minutes.';

    /** The forms a typed moment takes, as a `datetime-local` field sends it, to the minute or the second, each with how it is written back. */
    private const array TYPED_FORMATS = ['!Y-m-d\TH:i' => 'Y-m-d\TH:i', '!Y-m-d\TH:i:s' => 'Y-m-d\TH:i:s'];

    /** Whether readOrganization was asked in this request. */
    private bool $asked = false;

    /** What it answered; null for a refusal or an answer that could not be read. */
    private ?Organization $organization = null;

    /** @var ?PendingCall<Organization> readOrganization added to the request's pool; null where it was not. */
    private ?PendingCall $pending = null;

    /** Whether the page asked for the organization ({@see ask()}), beside the shell's asking for every page. */
    private bool $askedByPage = false;

    /** @var ?\Closure(): mixed What is read before the organization is first answered; null for nothing ({@see readsAfter()}). */
    private ?\Closure $first = null;

    /**
     * @param  ApiClient  $api  The API.
     * @param  ?ApiPool  $pool  The request's reads sent together; null for one made by hand over a client of
     *                          its own, which reads alone.
     */
    public function __construct(private readonly ApiClient $api, private readonly ?ApiPool $pool = null) {}

    /**
     * Ask for the organization in the request's pool, once, where it has not been read and there is a pool;
     * asking counts as having read it, so the header draws the logo.
     */
    #[\Override]
    public function ask(): void
    {
        $this->askedByPage = true;
        $this->askForTheShell();
    }

    /**
     * Ask for the organization in the request's pool, once, where it has not been read and there is a pool,
     * for the shell of whatever page the request draws: it goes in the page's first round, or is sent when
     * first needed. Unlike {@see ask()}, it does not count as having read it, so a page that names the
     * system or a sample in place of the organization still draws no logo.
     */
    public function askForTheShell(): void
    {
        if (! $this->asked && $this->pending === null) {
            $this->pending = $this->pool?->readOrganization();
        }
    }

    /**
     * Read something first, alone, before the organization is first answered in this request: on a page
     * whose shell reads who is calling, that read (App\Http\Middleware\AskShellReads), so it goes first
     * and the organization goes after it, with the page's own reads where the page sends them together.
     *
     * @param  \Closure(): mixed  $first  What to read first.
     */
    public function readsAfter(\Closure $first): void
    {
        $this->first = $first;
    }

    /**
     * The organization as readOrganization answers it, read once a request.
     *
     * @return ?Organization Null when the API refused or answered what the client cannot read.
     */
    public function organization(): ?Organization
    {
        if (! $this->asked) {
            $this->asked = true;
            if ($this->first !== null) {
                ($this->first)();
            }
            try {
                $result = $this->pending !== null ? $this->getResult($this->pending) : $this->api->readOrganization();
                $this->organization = $result instanceof Refusal ? null : $result;
            } catch (UnexpectedAnswer) {
                $this->organization = null;
            }
        }

        return $this->organization;
    }

    /**
     * What the call asked in the pool answered, or, where the round it went in failed before it was answered
     * (a page that then draws its error page still draws the organization's name), what it answers read alone.
     *
     * @param  PendingCall<Organization>  $pending  The call asked.
     */
    private function getResult(PendingCall $pending): Organization|Refusal
    {
        try {
            return $pending->answer();
        } catch (\LogicException) {
            return $this->api->readOrganization();
        }
    }

    /**
     * What the organization calls itself, for a page's title and its layout.
     *
     * @return string Its name, or the system's own when the API does not say.
     */
    public function name(): string
    {
        $name = $this->organization()?->name;

        return $name !== null && trim($name) !== '' ? $name : self::NO_NAME;
    }

    /**
     * The organization's logo, which a page's header draws in place of the name it shows (OPS-9), where
     * that name is the organization's own and this request has already read the organization, or asked for
     * it ({@see ask()}), whose answer it then reads. It never asks for the organization itself, so a page
     * that asks the API nothing, or names the system or a sample in place of the organization, draws the
     * name and makes no call for a logo.
     *
     * @param  string  $shownName  The name the page shows in its header.
     * @return ?OrganizationLogo Null where none is set, or the name shown is not the organization's own.
     */
    public function logo(string $shownName): ?OrganizationLogo
    {
        if (! $this->asked && ! $this->askedByPage) {
            return null;
        }
        $organization = $this->organization();

        return $organization !== null && $shownName === $this->name() ? $organization->logo : null;
    }

    /**
     * The organization's currency, as readOrganization answers it: every amount a page shows of the
     * organization's own, and every amount a form takes in it, is in this currency. No page names a currency
     * to fall back on (docs/codingStandards.md, Database and data), so where it cannot be read the page is
     * refused with the refusal this answers.
     */
    public function currency(): string|ShownRefusal
    {
        $currency = $this->organization()?->currency;

        return is_string($currency) && preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : new ShownRefusal(RefusalCode::Unavailable->value, self::NO_CURRENCY);
    }

    /**
     * The organization's time zone, or UTC where the API does not answer one this frontend knows.
     */
    public function zone(): \DateTimeZone
    {
        return $this->knownZone() ?? new \DateTimeZone('UTC');
    }

    /**
     * A moment as a page shows it, in the organization's time zone with the zone named, or what to show
     * for none.
     *
     * @param  ?\DateTimeInterface  $moment  The moment, as the API gave it.
     * @param  string  $none  What to show when there is none.
     */
    public function show(?\DateTimeInterface $moment, string $none = 'Never'): string
    {
        return $moment === null ? $none : \DateTimeImmutable::createFromInterface($moment)->setTimezone($this->zone())->format(self::SHOWN);
    }

    /**
     * The day of a moment as a page shows it, in the organization's time zone: `4 Nov 2026`; what to show
     * for none.
     *
     * @param  ?\DateTimeInterface  $moment  The moment, as the API gave it.
     * @param  string  $none  What to show when there is none.
     */
    public function showDay(?\DateTimeInterface $moment, string $none = 'Never'): string
    {
        return $moment === null ? $none : \DateTimeImmutable::createFromInterface($moment)->setTimezone($this->zone())->format(self::DAY);
    }

    /**
     * A moment as a `datetime-local` field holds it, in the organization's time zone.
     *
     * @param  ?\DateTimeInterface  $moment  The moment; null for an empty field.
     */
    public function forField(?\DateTimeInterface $moment): string
    {
        return $moment === null ? '' : \DateTimeImmutable::createFromInterface($moment)->setTimezone($this->zone())->format(self::FIELD);
    }

    /**
     * The moment a date-and-time field gave, read in the organization's time zone.
     *
     * @param  string  $value  What the field sent.
     * @param  string  $field  The field, as the operation names it, which a refusal marks.
     * @return \DateTimeImmutable|ShownRefusal|null The moment, in UTC; null for an empty field; `invalidArgument`
     *                                              for one that is not a date and time, or a time the
     *                                              clocks skip that day; `unavailable`
     *                                              when the organization's zone could not be read, so
     *                                              the moment cannot be read either.
     */
    public function fromField(string $value, string $field): \DateTimeImmutable|ShownRefusal|null
    {
        if (trim($value) === '') {
            return null;
        }
        $zone = $this->knownZone();
        if ($zone === null) {
            return new ShownRefusal(RefusalCode::Unavailable->value, 'Nothing was changed: the organization\'s time zone could not be read, so the time you typed cannot be read either. Try again in a minute.', [$field => 'Try again in a minute.']);
        }
        $moment = self::read($value, $zone);
        if ($moment === null) {
            return new ShownRefusal(RefusalCode::InvalidArgument->value, 'Nothing was changed: a time is not a date and time.', [$field => 'Give a date and a time, or leave it empty.']);
        }
        if ($moment === false) {
            return new ShownRefusal(RefusalCode::InvalidArgument->value, 'Nothing was changed: a time you gave does not happen, because the clocks go forward then.', [$field => 'Give a time outside the hour the clocks skip.']);
        }

        return $moment->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * The moment a date-and-time field gave, as {@see fromField()} reads it, but for a field sent back as
     * the form showed it: then the moment the form showed is kept, whichever of two moments its local time
     * names in the hour the clocks repeat.
     *
     * @param  string  $value  What the field sent.
     * @param  string  $field  The field, as the operation names it, which a refusal marks.
     * @param  string  $shown  The moment the form showed in the field, as the API gave it (ISO 8601);
     *                         empty when it showed none.
     * @return \DateTimeImmutable|ShownRefusal|null As {@see fromField()}.
     */
    public function fromFieldKeeping(string $value, string $field, string $shown): \DateTimeImmutable|ShownRefusal|null
    {
        $was = $shown === '' ? false : \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $shown);
        if ($was !== false && $this->knownZone() !== null && $value !== '' && $this->forField($was) === $value) {
            return $was->setTimezone(new \DateTimeZone('UTC'));
        }

        return $this->fromField($value, $field);
    }

    /**
     * The moments a filter form gives, each as it was typed in the organization's time zone.
     *
     * @param  array<string, string>  $given  The form's fields that were filled in, by name.
     * @param  list<string>  $names  The fields that hold a moment.
     * @return array<string, \DateTimeImmutable>|ShownRefusal Each moment given, by field; a refusal that
     *                                                        marks each field that is not a moment, or
     *                                                        says the zone could not be read.
     */
    public function typedMoments(array $given, array $names): array|ShownRefusal
    {
        $moments = [];
        $faults = [];
        foreach ($names as $name) {
            if (! isset($given[$name])) {
                continue;
            }
            $moment = $this->fromField($given[$name], $name);
            if ($moment instanceof ShownRefusal && $moment->knownCode() === RefusalCode::Unavailable) {
                return new ShownRefusal(RefusalCode::Unavailable->value, 'Nothing was searched: the organization\'s time zone could not be read. Try again in a minute.', $moment->fields);
            }
            if ($moment instanceof ShownRefusal) {
                $faults[$name] = 'This is not a date and time.';
            } elseif ($moment !== null) {
                $moments[$name] = $moment;
            }
        }

        return $faults === [] ? $moments : new ShownRefusal(RefusalCode::InvalidArgument->value, 'Nothing was searched: a time is not one this page can read.', $faults);
    }

    /**
     * The organization's zone when the API answered one this frontend knows.
     */
    private function knownZone(): ?\DateTimeZone
    {
        $zone = $this->organization()?->timeZone;

        return $zone !== null && in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true) ? new \DateTimeZone($zone) : null;
    }

    /**
     * A moment as a `datetime-local` field sends it, to the minute or the second.
     *
     * @param  string  $typed  What was typed.
     * @param  \DateTimeZone  $zone  The zone it is read in.
     * @return \DateTimeImmutable|false|null The moment; false for a local time the clocks skip, which PHP
     *                                       would move on by the hour skipped; null for one that is not a
     *                                       date and time.
     */
    private static function read(string $typed, \DateTimeZone $zone): \DateTimeImmutable|false|null
    {
        foreach (self::TYPED_FORMATS as $format => $written) {
            $moment = \DateTimeImmutable::createFromFormat($format, $typed, $zone);
            if ($moment !== false && \DateTimeImmutable::getLastErrors() === false) {
                return $moment->format($written) === $typed ? $moment : false;
            }
        }

        return null;
    }
}
