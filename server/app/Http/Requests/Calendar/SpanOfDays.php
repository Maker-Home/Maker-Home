<?php

declare(strict_types=1);

namespace App\Http\Requests\Calendar;

use App\Http\Requests\Sessions\SessionFields;
use Illuminate\Validation\Validator;

/**
 * The span of days of a read of the calendar (docs/design.md EVT-2, EVT-26): `from` and `until`, days
 * where the organization is, `Y-m-d`, the span ending on or after its first day and, unless the request
 * says its caller is not held to it, at most {@see self::MOST_DAYS} days after it. A request adds
 * {@see spanRules()} to its rules where both are required, or {@see openSpanRules()} where either may be
 * left out, and {@see spanChecks()} to its checks, which hold a span where both are sent, and reads the
 * days with {@see firstDay()} and {@see lastDay()}.
 */
trait SpanOfDays
{
    /** The most days a span lasts past its first. */
    public const int MOST_DAYS = 92;

    /**
     * The rules of the span's two days.
     *
     * @return array<string, list<string>>
     */
    protected function spanRules(): array
    {
        return [
            'from' => ['required', 'string', SessionFields::DAY_FORMAT],
            'until' => ['required', 'string', SessionFields::DAY_FORMAT],
        ];
    }

    /**
     * The rules of the span's two days, each of which may be left out, for a span open on that side.
     *
     * @return array<string, list<string>>
     */
    protected function openSpanRules(): array
    {
        return [
            'from' => ['sometimes', 'string', SessionFields::DAY_FORMAT],
            'until' => ['sometimes', 'string', SessionFields::DAY_FORMAT],
        ];
    }

    /**
     * The check the rules cannot state: the span ends on or after its first day, at most
     * {@see self::MOST_DAYS} days after it unless the caller is not held to that.
     *
     * @param  (\Closure(): bool)|null  $unbounded  Whether the caller is not held to the most days, asked only
     *                                              of a span longer than that; null where every caller is.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    protected function spanChecks(?\Closure $unbounded = null): array
    {
        return [
            'until' => function (Validator $validator) use ($unbounded): void {
                $from = $this->input('from');
                $until = $this->input('until');
                if (! $validator->errors()->isEmpty() || ! is_string($from) || ! is_string($until)) {
                    return;
                }
                $days = (int) round(((new \DateTimeImmutable($until.' 12:00', new \DateTimeZone('UTC')))->getTimestamp() - (new \DateTimeImmutable($from.' 12:00', new \DateTimeZone('UTC')))->getTimestamp()) / 86400);
                if ($days < 0 || ($days > self::MOST_DAYS && ($unbounded === null || ! $unbounded()))) {
                    $validator->errors()->add('until', 'The span ends on or after its first day, and at most '.self::MOST_DAYS.' days after it.');
                }
            },
        ];
    }

    /**
     * The span's first day, `Y-m-d`, once the request is valid.
     */
    public function firstDay(): string
    {
        return (string) $this->validated('from');
    }

    /**
     * The span's last day, `Y-m-d`, once the request is valid.
     */
    public function lastDay(): string
    {
        return (string) $this->validated('until');
    }
}
