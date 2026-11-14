<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * What the server holds about the token a call was made with (docs/design.md API-15, SSO-14, SEC-21):
 * who it stands for, its client, its scope, its times, its sign-in session with when each factor was
 * last proven there, and whether the person's roles count now. Every field is there for every caller:
 * the only caller who reaches it is the person the token stands for. A personal token names no client and no
 * sign-in session, only itself, and proves no factor. The token itself is never in an answer.
 */
final readonly class CurrentToken implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $personId  The person it stands for.
     * @param  ?PublicId  $clientId  The client it was issued to; null for a personal token.
     * @param  ?PublicId  $personalTokenId  The personal token it is; null for a client's token.
     * @param  TokenScope  $scope  Its scope.
     * @param  \DateTimeInterface  $issuedAt  When it was issued.
     * @param  \DateTimeInterface  $expiresAt  When it runs out.
     * @param  ?PublicId  $signInSessionId  Its sign-in session; null for a personal token.
     * @param  list<FactorProof>  $factors  When and how each factor was last proven in that session.
     * @param  bool  $rolePowersLive  Whether the person's roles count now. They do for a set time after the second factor was last proven, and for a shorter time idle (SEC-21).
     * @param  ?\DateTimeInterface  $rolePowersUntil  When they stop counting unless the second factor is given again.
     */
    public function __construct(
        #[Visibility(VisibilityClass::SignIn)] #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::SignIn)] #[AlwaysPresent] public ?PublicId $clientId,
        #[Visibility(VisibilityClass::SignIn)] #[AlwaysPresent] public ?PublicId $personalTokenId,
        #[Visibility(VisibilityClass::SignIn)] #[AlwaysPresent] public TokenScope $scope,
        #[Visibility(VisibilityClass::SignIn)] #[AlwaysPresent] public \DateTimeInterface $issuedAt,
        #[Visibility(VisibilityClass::SignIn)] #[AlwaysPresent] public \DateTimeInterface $expiresAt,
        #[Visibility(VisibilityClass::SignIn)] #[AlwaysPresent] public ?PublicId $signInSessionId,
        #[Visibility(VisibilityClass::SignIn)] #[AlwaysPresent] public array $factors,
        #[Visibility(VisibilityClass::SignIn)] #[AlwaysPresent] public bool $rolePowersLive,
        #[Visibility(VisibilityClass::SignIn)] #[AlwaysPresent] public ?\DateTimeInterface $rolePowersUntil,
    ) {}

    /**
     * The person the token stands for.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }
}
