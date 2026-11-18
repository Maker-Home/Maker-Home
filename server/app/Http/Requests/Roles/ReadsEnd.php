<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;
use Psr\Clock\ClockInterface;

/**
 * The end of a holding as a form request takes it (docs/design.md PRM-6): `endsAt`, a moment in ISO 8601
 * still to come, or null for a holding that lasts until it is ended.
 */
trait ReadsEnd
{
    /**
     * The formats an end is accepted in: ISO 8601 with an offset or `Z`, with no fraction of a second,
     * with milliseconds or with microseconds.
     */
    private static function momentFormats(): string
    {
        return 'Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';
    }

    /**
     * The check that an end is still to come.
     *
     * @param  ClockInterface  $clock  The time now.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(ClockInterface $clock): array
    {
        return ['endsAt' => function (Validator $validator) use ($clock): void {
            $endsAt = $this->input('endsAt');
            if ($validator->errors()->isEmpty() && is_string($endsAt) && CarbonImmutable::parse($endsAt)->lessThanOrEqualTo($clock->now())) {
                $validator->errors()->add('endsAt', 'The end time must be in the future.');
            }
        }];
    }

    /**
     * When the holding ends; null to hold until it is ended.
     */
    public function endsAt(): ?\DateTimeImmutable
    {
        $endsAt = $this->validated('endsAt');

        return is_string($endsAt) ? CarbonImmutable::parse($endsAt)->utc()->toDateTimeImmutable() : null;
    }
}
