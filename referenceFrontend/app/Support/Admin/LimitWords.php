<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\CountedBy;
use App\ApiClient\RateLimitClass;

/**
 * The words the rate limits screens show for the catalogues' values (docs/design.md SEC-28), for an admin
 * who has never seen the code. A value this frontend's client does not know reads as words made from its
 * text, never as the code value.
 */
final readonly class LimitWords
{
    /**
     * A type of rate limit.
     *
     * @param  RateLimitClass|string  $class  The type, or a value the client does not know.
     */
    public static function limit(RateLimitClass|string $class): string
    {
        return match (RateLimitClass::tryFrom($class instanceof RateLimitClass ? $class->value : $class)) {
            RateLimitClass::PublicReading => 'Visitors viewing pages',
            RateLimitClass::PublicWriting => 'Visitors sending forms',
            RateLimitClass::SignIn => 'Signing in',
            RateLimitClass::SignInStep => 'The later steps of signing in',
            RateLimitClass::Checkout => 'Paying without signing in',
            RateLimitClass::SignedInMember => 'Members on their own pages',
            RateLimitClass::Admin => 'Admins at work',
            RateLimitClass::Integration => 'API keys',
            RateLimitClass::AccessCheck => 'Door and tool readers',
            RateLimitClass::IncomingNotification => 'Incoming webhooks',
            RateLimitClass::ClassScheduling => 'Instructors scheduling classes',
            RateLimitClass::CheckIn => 'Checking people in at classes',
            RateLimitClass::EventWalkInCode => 'Instructors adding walk-ins',
            RateLimitClass::FeedbackReport => 'People sending feedback',
            RateLimitClass::RegistrationMessage => 'Messages about class registrations',
            null => Words::of($class),
        };
    }

    /**
     * What a limit counts by, as the page's column "Per" shows it.
     *
     * @param  CountedBy|string  $countedBy  What it counts by, or a value the client does not know.
     */
    public static function countedBy(CountedBy|string $countedBy): string
    {
        return match ($countedBy) {
            CountedBy::Address => 'IP address',
            CountedBy::Target => 'Account or address tried',
            CountedBy::Person => 'Person',
            CountedBy::Token => 'Personal access token',
            CountedBy::Key => 'API key',
            default => Words::of($countedBy),
        };
    }

    /**
     * How long a caller over a limit waits, in plain words.
     *
     * @param  int  $seconds  The wait, in seconds.
     */
    public static function wait(int $seconds): string
    {
        return match (true) {
            $seconds <= 1 => 'A moment',
            $seconds < 120 => $seconds.' seconds',
            $seconds < 7200 => intdiv($seconds + 30, 60).' minutes',
            default => intdiv($seconds + 1800, 3600).' hours',
        };
    }
}
