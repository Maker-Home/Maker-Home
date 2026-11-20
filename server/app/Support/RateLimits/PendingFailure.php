<?php

declare(strict_types=1);

namespace App\Support\RateLimits;

use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * A failure counted for a call before its operation runs (docs/design.md SEC-7): every call of a class
 * that counts failures in the rate limit step is counted as one at once, so calls sent side by side are
 * held at the failure number however many are in flight, and the step settles it on the way out, keeping
 * it for an answer that fails and taking it back for any other. It is kept on the request between the two.
 */
final readonly class PendingFailure
{
    /** The request attribute it is kept under. */
    private const string ATTRIBUTE = 'mh.pendingFailure';

    /**
     * @param  RateLimitClass  $class  The call's class.
     * @param  CountedBy  $countedBy  What the source is counted by.
     * @param  string  $subject  The source.
     * @param  string  $key  The limiter's key of the source's failures in the minute it was counted in.
     * @param  CarbonImmutable  $endsAt  When that minute ends.
     * @param  int  $count  The source's failures in the minute with this one, as it was counted.
     * @param  int  $maximum  The class's failure number when it was counted.
     */
    public function __construct(
        public RateLimitClass $class,
        public CountedBy $countedBy,
        public string $subject,
        public string $key,
        public CarbonImmutable $endsAt,
        public int $count,
        public int $maximum,
    ) {}

    /**
     * Keep it on the request, for the step to settle.
     *
     * @param  Request  $request  The call.
     */
    public function keepOn(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }

    /**
     * Take the failure counted for a call off the request, so it is settled once; null when none was.
     *
     * @param  Request  $request  The call.
     */
    public static function takeFrom(Request $request): ?self
    {
        $pending = $request->attributes->get(self::ATTRIBUTE);
        $request->attributes->remove(self::ATTRIBUTE);

        return $pending instanceof self ? $pending : null;
    }
}
