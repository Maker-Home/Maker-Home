<?php

declare(strict_types=1);

namespace App\Support\RateLimits;

use Illuminate\Http\Request;

/**
 * What a call is aimed at, for a class that is also counted by target (docs/design.md SEC-7): an
 * account, an address an emailed link goes to, an event's seats.
 *
 * No operation declares a target yet (API-10, R47); the sign-in pages are where the target is known.
 * Code that knows it keeps it on the request before the limiter counts, and the limiter then counts the
 * call against that target as well as against its source.
 */
final readonly class RateLimitTarget
{
    /** The request attribute it is kept under. */
    private const string ATTRIBUTE = 'mh.rateLimitTarget';

    /**
     * @param  string  $subject  A few words naming the target, the same for every call at it, such as
     *                           `signInAddress:someone@example.org`.
     * @param  ?string  $setting  The setting that holds how many calls at this target a minute are let
     *                            through, where the target is not counted by its class's number: an
     *                            address a member typed is counted by its own, so the class's allowance
     *                            never loosens the brake on mail to a stranger's address (SEC-14). Null for
     *                            the class's own.
     *
     * @throws \InvalidArgumentException When it is empty.
     */
    public function __construct(public string $subject, public ?string $setting = null)
    {
        if ($subject === '') {
            throw new \InvalidArgumentException('A target names what it is.');
        }
    }

    /**
     * The target kept on a request, if any.
     *
     * @param  Request  $request  The request.
     */
    public static function of(Request $request): ?self
    {
        $target = $request->attributes->get(self::ATTRIBUTE);

        return $target instanceof self ? $target : null;
    }

    /**
     * Keep this target on a request, for the limiter.
     *
     * @param  Request  $request  The request.
     */
    public function keepOn(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }
}
