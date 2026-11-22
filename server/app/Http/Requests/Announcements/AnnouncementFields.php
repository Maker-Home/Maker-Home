<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcements;

use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What posting and changing an announcement share (docs/design.md MSG-12): how its start and end are
 * written, and its website choice, each read from the request as a typed value.
 */
trait AnnouncementFields
{
    /**
     * The formats a moment is accepted in: ISO 8601 with an offset or `Z`, with no fraction of a second, with
     * milliseconds or with microseconds. Laravel's rule passes a value only when it formats back to the same
     * text, so each form is named: `p` writes `Z` for UTC, where `P` writes `+00:00`.
     */
    private const string MOMENT_FORMATS = 'Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';

    /** What a person is told of a start that has passed. */
    private const string START_PASSED = 'The start has passed.';

    /**
     * The rules of a moment.
     *
     * @param  string  $presence  `required` or `sometimes`.
     * @return list<string>
     */
    private static function momentRules(string $presence): array
    {
        return [$presence, 'string', 'date_format:'.self::MOMENT_FORMATS];
    }

    /**
     * The rules of the website choice.
     *
     * @param  string  $presence  `required` or `sometimes`.
     * @return list<mixed>
     */
    private static function visibilityRules(string $presence): array
    {
        return [$presence, Rule::enum(AnnouncementWebsiteVisibility::class)];
    }

    /**
     * A moment as it arrived, where its rules passed; null where they did not, or it was not sent.
     *
     * @param  Validator  $validator  The validator, its rules run.
     * @param  string  $field  The field.
     */
    private function momentSent(Validator $validator, string $field): ?CarbonImmutable
    {
        $value = $this->input($field);

        return is_string($value) && ! $validator->errors()->has($field) ? CarbonImmutable::parse($value)->utc() : null;
    }

    /**
     * A moment, checked; null where it was left out.
     *
     * @param  string  $field  The field.
     */
    private function moment(string $field): ?CarbonImmutable
    {
        $value = $this->validated($field);

        return is_string($value) ? CarbonImmutable::parse($value)->utc() : null;
    }

    /**
     * The website choice, checked; null where it was left out.
     */
    public function websiteVisibility(): ?AnnouncementWebsiteVisibility
    {
        $visibility = $this->validated('websiteVisibility');

        return is_string($visibility) ? AnnouncementWebsiteVisibility::from($visibility) : null;
    }
}
