<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendSecondFactorStep;

use App\Enums\FrontendSignIn\AuthenticationWay;
use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Support\Contract\Example;
use App\Support\SecondFactorPages\StepOffer;

/**
 * The step after the first factor as a first-party frontend draws it (SEC-2, SEC-59,
 * API-13): the ways the person can give their second factor at the frontend's address, the options of the
 * passkey challenge the step began where a passkey is one of them, and whether the person's passkeys all
 * belong to another address, which the page says beside the recovery code it offers.
 *
 * `state` is `secondFactorNeeded` while the step waits for an answer. It is `newPasswordNeeded`, with no
 * ways, for a set-up or reset link whose person has no second factor to give: such a link needs no step,
 * and the frontend goes on to the page that chooses the password.
 */
#[Example(['state' => 'secondFactorNeeded', 'ways' => ['authenticatorCode', 'recoveryCode'], 'passkeyOptions' => null, 'elsewhere' => false])]
final readonly class SecondFactorStep
{
    /**
     * @param  FrontendSignInState  $state  `secondFactorNeeded` while the step waits, or `newPasswordNeeded` where a link needs no step.
     * @param  list<AuthenticationWay>  $ways  The ways offered, in the order a page offers them: a passkey or security key, a code from an authenticator app, a recovery code. None where the link needs no step.
     * @param  ?array<string, mixed>  $passkeyOptions  The options of the passkey challenge for the browser's passkey call, good for one answer to this step; null where no passkey is offered.
     * @param  bool  $elsewhere  Whether the person has a passkey and none made at the frontend's address: their passkey works at the sign-in pages of another address.
     */
    public function __construct(
        public FrontendSignInState $state,
        public array $ways,
        public ?array $passkeyOptions,
        public bool $elsewhere,
    ) {}

    /**
     * The answer for a step that waits.
     *
     * @param  StepOffer  $offer  What the step offers.
     *
     * @throws \JsonException When the passkey options cannot be written as JSON.
     */
    public static function of(StepOffer $offer): self
    {
        $options = null;
        $json = $offer->passkeyOptionsJson();
        if ($json !== null) {
            // Read back with objects kept, so an empty object of the options stays one.
            $read = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
            $options = $read instanceof \stdClass ? get_object_vars($read) : [];
        }

        return new self(
            FrontendSignInState::SecondFactorNeeded,
            array_map(static fn (string $way): AuthenticationWay => AuthenticationWay::from($way), $offer->wayValues()),
            $options,
            $offer->elsewhere,
        );
    }

    /**
     * The answer for a link whose person has no second factor, which needs no step.
     */
    public static function notNeeded(): self
    {
        return new self(FrontendSignInState::NewPasswordNeeded, [], null, false);
    }
}
