<?php

declare(strict_types=1);

namespace App\Support\RateLimits;

use App\Http\Middleware\CountTarget;
use App\Services\SignInPages\AddressFingerprints;
use Illuminate\Http\Request;

/**
 * What a call is aimed at, for a class that is also counted by target (docs/design.md SEC-7): an
 * account, an address an emailed link goes to, an event's seats.
 *
 * An operation declares its target on its route (API-10, R47), and the API layer counts it in a step of
 * its own once the caller is known to be allowed ({@see CountTarget}). A sign-in
 * page, where the target is known in code, keeps it on the request before the limiter counts, and the
 * limiter then counts the call against that target as well as against its source. A target on a class
 * that counts none is a fault the limiter throws for, never a target passed over.
 *
 * A target is counted by its class's number, but where it names a setting of its own: then it is counted
 * by that setting's number, under the setting's name, so every class aimed at it adds to one count. An
 * address a member typed for their own messages, made only by {@see self::typedAddress()}, always names
 * the typed address's setting, so the class's allowance never loosens the brake on mail to a stranger's
 * address (SEC-14). An operation that declares a setting for its target names it on its route
 * ({@see CountTarget::caller()}), as the website directory's search does (DIR-2).
 */
final readonly class RateLimitTarget
{
    /** The request attribute it is kept under. */
    private const string ATTRIBUTE = 'mh.rateLimitTarget';

    /** How the subject of a typed address begins; the address's fingerprint follows. */
    private const string TYPED_ADDRESS = 'typedAddress:';

    /**
     * @param  string  $subject  A few words naming the target, the same for every call at it, such as
     *                           `signInLink:` and a session's id.
     * @param  ?string  $countedUnder  The setting whose number it is counted by, in place of its class's;
     *                                 null for its class's number.
     *
     * @throws \InvalidArgumentException When it is empty, names a typed address made by hand, or names an
     *                                   empty setting.
     */
    public function __construct(public string $subject, private ?string $countedUnder = null)
    {
        if ($subject === '' || $countedUnder === '') {
            throw new \InvalidArgumentException('A target names what it is, and a setting it is counted by names that setting.');
        }
        if (str_starts_with($subject, self::TYPED_ADDRESS) && preg_match('/^'.self::TYPED_ADDRESS.'[0-9a-f]{64}$/', $subject) !== 1) {
            throw new \InvalidArgumentException('A typed address is a target made by RateLimitTarget::typedAddress(), from its fingerprint.');
        }
    }

    /**
     * The target of mail to an address a person typed for their own messages (SEC-14): the address by the
     * one form it is counted in, trimmed, in lower case and hashed under its key, so two spellings of one
     * address are one count and no address is kept in the open.
     *
     * @param  string  $address  The address, as typed or stored.
     * @param  AddressFingerprints  $fingerprints  The one form an address is counted by.
     */
    public static function typedAddress(string $address, AddressFingerprints $fingerprints): self
    {
        return new self(self::TYPED_ADDRESS.$fingerprints->of($address));
    }

    /**
     * The setting that holds how many calls at this target a minute are let through, where the target is
     * not counted by its class's number; the count is then kept under the setting's name, shared by every
     * class. Null for a target counted by its class's own number, apart for each class.
     */
    public function setting(): ?string
    {
        return str_starts_with($this->subject, self::TYPED_ADDRESS) ? RateLimitSettings::TYPED_ADDRESS_PER_TARGET : $this->countedUnder;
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
