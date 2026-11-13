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
 * The organization's time zone, in which every moment is shown and every moment a person types is read
 * (docs/codingStandards.md, Database and data: times are stored in UTC and shown in the organization's
 * time zone). It is a setting the API gives in readOrganization, read once a request; when that cannot
 * be read, or names no zone this frontend knows, times are in UTC, and say so.
 */
final class OrganizationTime
{
    /** The form a typed moment takes, as a `datetime-local` field sends it, to the minute or the second. */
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
     * The organization's time zone.
     */
    public function zone(): \DateTimeZone
    {
        $zone = $this->organization()?->timeZone;

        return $zone !== null && in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)
            ? new \DateTimeZone($zone)
            : new \DateTimeZone('UTC');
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
     * A moment as a person typed it, in the organization's time zone.
     *
     * @param  string  $typed  What the field sent.
     * @return ?\DateTimeImmutable Null when it is not a moment in the form a `datetime-local` field sends.
     */
    public function typed(string $typed): ?\DateTimeImmutable
    {
        foreach (self::TYPED_FORMATS as $format) {
            $moment = \DateTimeImmutable::createFromFormat($format, $typed, $this->zone());
            if ($moment !== false && \DateTimeImmutable::getLastErrors() === false) {
                return $moment;
            }
        }

        return null;
    }

    /**
     * A moment as a `datetime-local` field shows it, in the organization's time zone.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    public function forField(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone($this->zone())->format('Y-m-d\TH:i');
    }

    /**
     * The moments a filter form gives, each as it was typed in the organization's time zone.
     *
     * @param  array<string, string>  $given  The form's fields that were filled in, by name.
     * @param  list<string>  $names  The fields that hold a moment.
     * @return array<string, \DateTimeImmutable>|ShownRefusal Each moment given, by field; a refusal that
     *                                                        marks each field that is not a moment.
     */
    public function typedMoments(array $given, array $names): array|ShownRefusal
    {
        $moments = [];
        $faults = [];
        foreach ($names as $name) {
            if (! isset($given[$name])) {
                continue;
            }
            $moment = $this->typed($given[$name]);
            if ($moment === null) {
                $faults[$name] = 'This is not a date and time.';
            } else {
                $moments[$name] = $moment;
            }
        }

        return $faults === [] ? $moments : new ShownRefusal(RefusalCode::Malformed->value, 'Nothing was searched: a time is not one this page can read.', $faults);
    }
}
