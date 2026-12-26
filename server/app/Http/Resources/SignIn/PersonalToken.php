<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Reference;
use App\Models\SignIn\SignInSession;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A token a member made for their own scripts (API-18), named by its id, never by the
 * token, which is shown once when it is made, with whose it is and what it may do as its person chose it
 * then.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Inventory script', 'createdAt' => '2030-01-15T14:05:00Z', 'lastUsedAt' => '2030-05-04T18:30:00Z', 'expiresAt' => '2030-06-04T18:30:00Z', 'scopes' => ['everything']])]
final readonly class PersonalToken implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The personal token's id. It is not the token.
     * @param  Reference  $person  Whose token it is.
     * @param  string  $name  What the member called it.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $lastUsedAt  When it was last used; null if never.
     * @param  \DateTimeInterface  $expiresAt  When it ends.
     * @param  list<TokenScope>  $scopes  What it may do: everything, or the entries of the choice its person
     *                                    made for it, in the catalogue's order (`x-catalogues.scopes`).
     * @param  PublicId  $personId  The member it belongs to, who names whose fields these are; not a field.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[References('person')] public Reference $person,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public string $name,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $lastUsedAt,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public \DateTimeInterface $expiresAt,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public array $scopes,
        private PublicId $personId,
    ) {}

    /**
     * The answer for a personal token's session.
     *
     * @param  SignInSession  $token  The token's session, with its person loaded.
     * @param  ?\DateTimeInterface  $lastUsedAt  When it was last used; null if never.
     *
     * @throws \LogicException When the session is not a personal token's, which has an end.
     */
    public static function of(SignInSession $token, ?\DateTimeInterface $lastUsedAt): self
    {
        if (! $token->isPersonalToken() || $token->expires_at === null) {
            throw new \LogicException('A personal token is a session of the personal token type, with an end.');
        }

        $person = $token->signedInPerson();

        return new self($token->publicId(), Reference::of($person), (string) $token->name, $token->created_at, $lastUsedAt, $token->expires_at, $token->chosenScopes(), $person->publicId());
    }

    /**
     * The member it belongs to.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
