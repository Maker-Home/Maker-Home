<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;

/**
 * Moments as the admin screens show them and take them: in the organization's time zone, which
 * `readOrganization` answers, while the API carries every moment in UTC (docs/codingStandards.md,
 * Database and data). The zone is asked for once a request; where the API does not answer it, moments
 * are shown and read in UTC, and say so.
 *
 * A form takes a moment as the browser's date-and-time field writes it, `2030-04-01T18:30`, in the
 * organization's zone.
 */
final class Moments
{
    /** How a moment is shown. */
    public const string SHOWN = 'j M Y, H:i';

    /** How a date-and-time field writes a moment. */
    public const string FIELD = 'Y-m-d\TH:i';

    /** The organization's zone, once asked for. */
    private ?\DateTimeZone $zone = null;

    /**
     * @param  ApiClient  $api  The API, for the organization's zone.
     */
    public function __construct(private readonly ApiClient $api) {}

    /**
     * A moment as a page shows it, or what to show for none.
     *
     * @param  ?\DateTimeInterface  $moment  The moment, as the API gave it.
     * @param  string  $none  What to show when there is none.
     */
    public function show(?\DateTimeInterface $moment, string $none = 'Never'): string
    {
        if ($moment === null) {
            return $none;
        }
        $shown = \DateTimeImmutable::createFromInterface($moment)->setTimezone($this->zone())->format(self::SHOWN);

        return $this->zone()->getName() === 'UTC' ? $shown.' UTC' : $shown;
    }

    /**
     * A moment as a date-and-time field holds it.
     *
     * @param  ?\DateTimeInterface  $moment  The moment; null for an empty field.
     */
    public function forField(?\DateTimeInterface $moment): string
    {
        return $moment === null ? '' : \DateTimeImmutable::createFromInterface($moment)->setTimezone($this->zone())->format(self::FIELD);
    }

    /**
     * The moment a date-and-time field gave, in the organization's zone.
     *
     * @param  string  $value  What the field sent.
     * @return \DateTimeImmutable|false|null Null for an empty field, false for one that is not a moment.
     */
    public function fromField(string $value): \DateTimeImmutable|false|null
    {
        if (trim($value) === '') {
            return null;
        }
        $moment = \DateTimeImmutable::createFromFormat('!'.self::FIELD, $value, $this->zone());
        if ($moment === false || $moment->format(self::FIELD) !== $value) {
            return false;
        }

        return $moment->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * The organization's time zone, or UTC where the API does not answer it.
     */
    public function zone(): \DateTimeZone
    {
        if ($this->zone !== null) {
            return $this->zone;
        }
        $this->zone = new \DateTimeZone('UTC');
        try {
            $organization = $this->api->readOrganization();
            if (! $organization instanceof Refusal) {
                $this->zone = new \DateTimeZone($organization->timeZone);
            }
        } catch (UnexpectedAnswer|\DateInvalidTimeZoneException) {
            // A zone the API does not answer, or one PHP does not know, leaves UTC, which the page names.
        }

        return $this->zone;
    }
}
