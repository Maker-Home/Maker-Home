<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\Organization;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\UnexpectedAnswer;
use App\Support\Api\ShownRefusal;

/**
 * The organization as every page shows it: its name, and its time zone, in which every moment is shown
 * and every moment a person types is read (docs/codingStandards.md, Database and data: times are stored
 * in UTC and shown in the organization's time zone; docs/design.md OPS-9). Both are settings the API
 * gives in readOrganization, read at most once a request. It is the one helper for moments on every
 * screen, and `<x-moment>` draws a moment through it.
 *
 * When readOrganization cannot be read, or names no zone this frontend knows, a moment is shown in UTC
 * and says so, and the name is the system's own. A moment a person typed is never read in UTC then: it
 * is refused, and the person tries again, since it would be hours off and nothing would say so.
 */
final class OrganizationTime
{
    /** How a moment is shown: the day, the minute and the zone. */
    public const string SHOWN = 'j M Y, H:i T';

    /** How a date-and-time field writes a moment. */
    public const string FIELD = 'Y-m-d\TH:i';

    /** What the pages call the organization when the API does not say. */
    public const string NO_NAME = 'MakerHome';

    /** The forms a typed moment takes, as a `datetime-local` field sends it, to the minute or the second. */
    private const array TYPED_FORMATS = ['!Y-m-d\TH:i', '!Y-m-d\TH:i:s'];

    /** Whether readOrganization was asked in this request. */
    private bool $asked = false;

    /** What it answered; null for a refusal or an answer that could not be read. */
    private ?Organization $organization = null;

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private readonly ApiClient $api) {}

    /**
     * The organization as readOrganization answers it, read once a request.
     *
     * @return ?Organization Null when the API refused or answered what the client cannot read.
     */
    public function organization(): ?Organization
    {
        if (! $this->asked) {
            $this->asked = true;
            try {
                $answer = $this->api->readOrganization();
                $this->organization = $answer instanceof Refusal ? null : $answer;
            } catch (UnexpectedAnswer) {
                $this->organization = null;
            }
        }

        return $this->organization;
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
     * @return \DateTimeImmutable|ShownRefusal|null The moment, in UTC; null for an empty field; `malformed`
     *                                              for one that is not a date and time; `unavailable`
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
            return new ShownRefusal(RefusalCode::Malformed->value, 'Nothing was changed: a time is not a date and time.', [$field => 'Give a date and a time, or leave it empty.']);
        }

        return $moment->setTimezone(new \DateTimeZone('UTC'));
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

        return $faults === [] ? $moments : new ShownRefusal(RefusalCode::Malformed->value, 'Nothing was searched: a time is not one this page can read.', $faults);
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
     */
    private static function read(string $typed, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        foreach (self::TYPED_FORMATS as $format) {
            $moment = \DateTimeImmutable::createFromFormat($format, $typed, $zone);
            if ($moment !== false && \DateTimeImmutable::getLastErrors() === false) {
                return $moment;
            }
        }

        return null;
    }
}
