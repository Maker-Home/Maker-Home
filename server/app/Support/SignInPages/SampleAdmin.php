<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Enums\EnvironmentName;
use App\Support\Database\RuntimeEnvironment;

/**
 * The sample admin of a development machine (docs/design.md OPS-37, D192): the system admin the sample
 * data makes, who signs in with the sample address and the sample password, and the short sign-in the
 * password form offers for them. The one home of the address, the short name and the password, and the
 * one place that decides where the short sign-in is offered, and that its password, shorter than any
 * least length, still signs in there.
 *
 * It is held by two checks that do not depend on each other: the sample data that makes this person
 * loads only where the environment is not production, and the short sign-in is offered only where the
 * environment is named as a developer's machine. Anywhere else the short name is an address like any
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
     * The address a typed address stands for: the sample address for the short name, where the short
     * sign-in is offered, and what was typed otherwise.
     *
     * @param  string  $typed  The address typed, trimmed.
     */
    public function addressFor(string $typed): string
    {
        return $this->isOffered() && strcasecmp($typed, self::SHORT_NAME) === 0 ? self::ADDRESS : $typed;
    }

    /**
     * Whether a right password shorter than the least length still signs in and proves (R99): only the
     * sample admin's, by their sample address, and only where the short sign-in is offered.
     *
     * @param  ?string  $signInAddress  The sign-in address of the person whose password it is.
     */
    public function mayKeepShortPassword(?string $signInAddress): bool
    {
        return $this->isOffered() && $signInAddress !== null && strcasecmp($signInAddress, self::ADDRESS) === 0;
    }
}
