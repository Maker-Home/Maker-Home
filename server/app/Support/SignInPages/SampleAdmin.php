<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Enums\EnvironmentName;
use App\Support\Database\RuntimeEnvironment;

/**
 * The sample admins of a development machine (docs/design.md OPS-37): the system admin the sample data
 * makes, and a second sample sign-in who holds the Membership role alone, so that a developer sees the
 * controls such a person may not use drawn disabled. Each signs in with a sample address and a sample
 * password, and the password form offers a short sign-in for each. The one home of their addresses,
 * short names and passwords, and the one place that decides where the short sign-in is offered, that
 * their passwords, shorter than any least length, still sign in there, and that their sample passwords
 * sign in nowhere else.
 *
 * They are held by two checks that do not depend on each other: the sample data that makes them loads
 * only where the environment is not production, and the short sign-in is offered only where the
 * environment is named as a developer's machine. Anywhere else a short name is an address like any
 * other, which nobody has, and the form answers it as it answers any address.
 */
final readonly class SampleAdmin
{
    /** The address the sample admin signs in with. */
    public const string ADDRESS = 'admin@example.org';

    /** The word the password form takes for that address, where the short sign-in is offered. */
    public const string SHORT_NAME = 'admin';

    /** The sample admin's password: a development value, and no secret. */
    public const string PASSWORD = 'admin';

    /** The name the sample admin is given when the sample data makes them. */
    public const string NAME = 'Sample Admin';

    /** The address the second sample sign-in, who holds the Membership role alone, signs in with. */
    public const string MEMBERSHIP_ADDRESS = 'membership@example.org';

    /** The word the password form takes for that address, where the short sign-in is offered. */
    public const string MEMBERSHIP_SHORT_NAME = 'membership';

    /** The second sample sign-in's password: a development value, and no secret. */
    public const string MEMBERSHIP_PASSWORD = 'membership';

    /** The name the second sample sign-in is given when the sample data makes them. */
    public const string MEMBERSHIP_NAME = 'Sample Membership';

    /** @var array<string, array{string, string}> Each sample admin's short name, with their address and their password. */
    private const array SIGN_INS = [
        self::SHORT_NAME => [self::ADDRESS, self::PASSWORD],
        self::MEMBERSHIP_SHORT_NAME => [self::MEMBERSHIP_ADDRESS, self::MEMBERSHIP_PASSWORD],
    ];

    /**
     * @param  RuntimeEnvironment  $environment  Where this runs.
     */
    public function __construct(private RuntimeEnvironment $environment) {}

    /**
     * Whether the short sign-in is offered here: only on a developer's machine, never in a test run or
     * anywhere the system is not told it is a developer's machine.
     */
    public function isOffered(): bool
    {
        return $this->environment->name === EnvironmentName::Local;
    }

    /**
     * Each sample admin's short name and password, in the order the sign-in page offers them.
     *
     * @return array<string, string> The password of each short name.
     */
    public function shortSignIns(): array
    {
        return array_map(static fn (array $signIn): string => $signIn[1], self::SIGN_INS);
    }

    /**
     * The address a typed address stands for: a sample address for its short name, where the short
     * sign-in is offered, and what was typed otherwise.
     *
     * @param  string  $typed  The address typed, trimmed.
     */
    public function addressFor(string $typed): string
    {
        if ($this->isOffered()) {
            foreach (self::SIGN_INS as $shortName => [$address]) {
                if (strcasecmp($typed, $shortName) === 0) {
                    return $address;
                }
            }
        }

        return $typed;
    }

    /**
     * The sample password of a sample admin's address, wherever this runs; null for any other address.
     *
     * @param  ?string  $signInAddress  A sign-in address.
     */
    public static function passwordOf(?string $signInAddress): ?string
    {
        if ($signInAddress === null) {
            return null;
        }
        foreach (self::SIGN_INS as [$address, $password]) {
            if (strcasecmp($signInAddress, $address) === 0) {
                return $password;
            }
        }

        return null;
    }

    /**
     * Whether a right password shorter than the least length still signs in and proves (R99): only a
     * sample admin's, by their sample address, and only where the short sign-in is offered.
     *
     * @param  ?string  $signInAddress  The sign-in address of the person whose password it is.
     */
    public function mayKeepShortPassword(?string $signInAddress): bool
    {
        return $this->isOffered() && self::passwordOf($signInAddress) !== null;
    }

    /**
     * Whether a right password is refused as a sample admin's sample password: it is that, by their
     * sample address, where the short sign-in is not offered. It then signs in and proves nothing, as a
     * password below the least length does, whatever its length, so a database that had the samples
     * loaded and is served anywhere else opens nothing by them.
     *
     * @param  ?string  $signInAddress  The sign-in address of the person whose password it is.
     * @param  string  $password  The password typed, already found right.
     */
    public function refusesSamplePassword(?string $signInAddress, #[\SensitiveParameter] string $password): bool
    {
        $sample = self::passwordOf($signInAddress);

        return ! $this->isOffered() && $sample !== null && hash_equals($sample, $password);
    }
}
