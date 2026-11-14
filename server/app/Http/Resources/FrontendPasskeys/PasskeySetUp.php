<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendPasskeys;

use App\Support\SecondFactor\PasskeyCeremony;

/**
 * A passkey's set-up begun in a browser, as the API gives it (docs/design.md SEC-2, D170): the options the
 * browser's WebAuthn call takes to make the credential. They are made for the frontend's own address, and
 * leave out the passkeys the person has there already. The set-up waits in this browser for its one
 * answer, for ten minutes.
 */
final readonly class PasskeySetUp
{
    /**
     * @param  string  $options  The options for the browser's call that makes a public-key credential, as JSON.
     */
    public function __construct(
        public string $options,
    ) {}

    /**
     * The answer for a ceremony begun.
     *
     * @param  PasskeyCeremony  $ceremony  The registration's ceremony.
     */
    public static function of(PasskeyCeremony $ceremony): self
    {
        return new self(json_encode($ceremony->forBrowser, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
