<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendSignIn;

use App\Support\Contract\Example;

/**
 * The challenge of a sign-in with a passkey alone, as a first-party frontend hands it to the browser
 * (docs/design.md SEC-70, API-13): the options of the browser's passkey call, in WebAuthn's JSON form with
 * every binary value in base64url, good for one answer. They allow every discoverable passkey of the
 * frontend's address, and require user verification.
 */
#[Example(['passkeyOptions' => ['challenge' => 'c2FtcGxlIGNoYWxsZW5nZQ', 'rpId' => 'members.example.org', 'userVerification' => 'required', 'timeout' => 60000]])]
final readonly class PasskeySignInChallenge
{
    /**
     * @param  array<string, mixed>  $passkeyOptions  The options of the challenge for the browser's passkey call, good for one answer.
     */
    public function __construct(
        public array $passkeyOptions,
    ) {}

    /**
     * The answer for a challenge begun.
     *
     * @param  array<array-key, mixed>  $forBrowser  The challenge's options for the browser.
     *
     * @throws \JsonException When the options cannot be written as JSON.
     */
    public static function of(array $forBrowser): self
    {
        // Read back with objects kept, so an empty object of the options stays one.
        $read = json_decode(json_encode($forBrowser, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), false, 512, JSON_THROW_ON_ERROR);

        return new self($read instanceof \stdClass ? get_object_vars($read) : []);
    }
}
