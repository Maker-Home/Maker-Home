<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Enums\Lists\DatePreset;

/**
 * A list's range of days and the preset that may name it in place of its bounds (docs/design.md ADM-1,
 * API-5), said on the form request where the rules are: `#[DayRange(from: 'raisedFrom', to:
 * 'raisedBefore', preset: 'raisedPreset', moments: true)]` for a range of moments, the first bound in and
 * the second out, and `#[DayRange(from: 'from', to: 'until', preset: 'datePreset', moments: false)]` for a
 * range of days, both in. The preset is one of {@see DatePreset}, resolved when the list is read, and is
 * refused beside either bound.
 *
 * The preset carries a {@see Filter} that reads what its bounds read, so the permission the contract
 * names on it is theirs, and `#[Describes(DayRange::DESCRIPTION, field: <preset>, checkedBeyondRules:
 * true)]`, one wording for every list. The generator stops at a range that names a field the rules do not
 * declare, at a preset with no such filter, and at a request with two ranges: the attribute may be
 * repeated so that it is the generator that says so, by the request's name.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class DayRange
{
    /** What the preset of every range means, for a client. */
    public const string DESCRIPTION = 'A range of whole days by name, in place of the range\'s own bounds: resolved in the organization\'s time zone when the list is read, so it always means the days around that day. It is never sent with a bound.';

    /**
     * @param  string  $from  The query field of its first bound.
     * @param  string  $to  The query field of its second bound.
     * @param  string  $preset  The query field of its preset.
     * @param  bool  $moments  Whether its bounds are moments, the first in and the second out; false for days, both in.
     */
    public function __construct(
        public string $from,
        public string $to,
        public string $preset,
        public bool $moments,
    ) {}

    /**
     * The range a form request declares; null where it declares none.
     *
     * @param  class-string  $request  The form request.
     *
     * @throws \LogicException When it declares more than one.
     */
    public static function of(string $request): ?self
    {
        $attributes = (new \ReflectionClass($request))->getAttributes(self::class);
        if (count($attributes) > 1) {
            throw new \LogicException("{$request} declares more than one range of days.");
        }

        return $attributes === [] ? null : $attributes[0]->newInstance();
    }
}
