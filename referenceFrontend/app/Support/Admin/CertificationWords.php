<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Certification;
use App\ApiClient\CertificationGrant;
use App\ApiClient\CertificationHolding;
use App\ApiClient\CertificationState as ApiState;
use App\ApiClient\GrantMethod;
use App\ApiClient\RenewalMethod;
use App\Enums\CertificationGrantMethod;
use App\Enums\CertificationState;

/**
 * A certification and a holding of one in the words the admin screens show (docs/design.md CERT-1,
 * CERT-4, CERT-6, CERT-9): how long a period lasts, where it is managed from, how it renews, and a
 * holding's state and last grant as the kit's card (`<x-certification>`) takes them. Every figure and
 * every state is the server's (P6): these only say it. A value a newer server sends that this frontend's
 * client does not know reads as its own words ({@see Words}).
 */
final class CertificationWords
{
    /** What a certification managed from no area is shown as. */
    public const string WHOLE_ORGANIZATION = 'The whole organization';

    /**
     * How long a period lasts: `365 days`, or `Does not expire`.
     *
     * @param  ?int  $validityDays  The days a period lasts, as the API gives them; null where it never expires.
     */
    public static function validity(?int $validityDays): string
    {
        return match (true) {
            $validityDays === null => 'Does not expire',
            $validityDays === 1 => '1 day',
            default => $validityDays.' days',
        };
    }

    /**
     * The area a certification is managed from, by name, or the whole organization.
     *
     * @param  Certification  $certification  The certification.
     */
    public static function managedFrom(Certification $certification): string
    {
        return $certification->area === null ? self::WHOLE_ORGANIZATION : $certification->area->name;
    }

    /**
     * A count of days as a sentence's part: `60 days`, `1 day`.
     *
     * @param  int  $days  The days.
     */
    public static function days(int $days): string
    {
        return $days === 1 ? '1 day' : $days.' days';
    }

    /**
     * The ways a certification may be renewed, joined: `Refresher course, New grant`, or `None` where it
     * is earned again from the start each time.
     *
     * @param  list<RenewalMethod|string>  $methods  The ways, as the API gives them.
     */
    public static function renewal(array $methods): string
    {
        if ($methods === []) {
            return 'None. It is earned again from the start each time.';
        }

        return implode(', ', array_map(self::renewalMethod(...), $methods));
    }

    /**
     * One way of renewal in words.
     *
     * @param  RenewalMethod|string  $method  The way, as the API gives it.
     */
    public static function renewalMethod(RenewalMethod|string $method): string
    {
        $method = is_string($method) ? (RenewalMethod::tryFrom($method) ?? $method) : $method;

        return match ($method) {
            RenewalMethod::RefresherCourse => 'Refresher course',
            RenewalMethod::Course => 'The course again',
            RenewalMethod::Grant => 'New grant by hand',
            default => Words::of($method),
        };
    }

    /**
     * A holding's state as the kit's card draws it. A state this frontend's client does not know is drawn
     * as lapsed: it is not one that counts.
     *
     * @param  ApiState|string  $state  The state, as the API gives it.
     */
    public static function state(ApiState|string $state): CertificationState
    {
        return CertificationState::tryFrom($state instanceof ApiState ? $state->value : $state) ?? CertificationState::Lapsed;
    }

    /**
     * A holding's state as a word, as the card says it: `Current`, `Due for renewal`.
     *
     * @param  ApiState|string  $state  The state, as the API gives it.
     */
    public static function stateWord(ApiState|string $state): string
    {
        return self::state($state)->word();
    }

    /**
     * How a grant was made, as the kit's card takes it; null for a way this frontend's client does not know.
     *
     * @param  CertificationGrant  $grant  The grant.
     */
    public static function method(CertificationGrant $grant): ?CertificationGrantMethod
    {
        return CertificationGrantMethod::tryFrom($grant->method instanceof GrantMethod ? $grant->method->value : $grant->method);
    }

    /**
     * How a grant was made, in words: `Granted by hand`.
     *
     * @param  CertificationGrant  $grant  The grant.
     */
    public static function methodWords(CertificationGrant $grant): string
    {
        return self::method($grant)?->words() ?? Words::of($grant->method);
    }

    /**
     * The day a grant was made, in the organization's time zone, as the API writes a day (2030-01-31), for
     * the kit's card.
     *
     * @param  CertificationGrant  $grant  The grant.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function grantedOn(CertificationGrant $grant, \DateTimeZone $zone): string
    {
        return $grant->grantedAt->setTimezone($zone)->format('Y-m-d');
    }

    /**
     * Whether a holding may still be revoked: one revoked already may not.
     *
     * @param  CertificationHolding  $holding  The holding.
     */
    public static function revocable(CertificationHolding $holding): bool
    {
        return $holding->revocation === null;
    }
}
