<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Services\SignIn\ReauthenticationService;
use Illuminate\Contracts\Config\Repository;

/**
 * Whether this install asks a reauthentication at all (docs/design.md SEC-59, API-10): the configuration
 * `auth.ask_reauthentication`, from MH_ASK_REAUTHENTICATION, off where it is not set. It is read here and
 * nowhere else.
 *
 * While it is off, every operation still declares what it asks, and the answer to whether a reauthentication
 * that counts is there is yes for every caller, with nothing read or written for it
 * ({@see ReauthenticationService}). The sign-in's own protections, a second factor's set-up among them,
 * hold whatever it says.
 */
final readonly class ReauthenticationSwitch
{
    /** The configuration key. */
    public const string KEY = 'auth.ask_reauthentication';

    /**
     * @param  Repository  $config  The server's configuration.
     */
    public function __construct(private Repository $config) {}

    /**
     * Whether a reauthentication is asked of the operations that declare one.
     */
    public function isOn(): bool
    {
        return $this->config->get(self::KEY) === true;
    }
}
