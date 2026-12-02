<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Contracts\Includes\RecordIncludeName;
use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\SignIn\CurrentTokenInclude;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Format;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\References;
use App\Support\Includes\Included;
use App\Support\PublicId;

/**
 * What the server holds about the token a call was made with (docs/design.md API-15, SSO-14, SEC-21,
 * R580): who it stands for, with their name, the address they sign in with and the permission keys they
 * hold apart from any one record, its client, its scopes, its times, its sign-in session with when each
 * factor was last proven there, whether the person's roles count now, whether they teach a class now or may
 * schedule one, whether they are on a family account, whether they are a member, and whether they have a picture
 * and when it was kept, so the header shows it. It is the one read of who is
 * calling, so a page's frame needs no other call about the caller. Every field is there for every caller:
 * the only caller who reaches it is the person the token stands for. A personal token names no client and no
 * sign-in session, only itself, and proves no factor. The token itself is never in an answer.
 */
final readonly class CurrentToken implements PersonRecordAnswer
{
    /**
     * @param  Reference  $person  The person it stands for.
     * @param  ?string  $signInAddress  The address they sign in with; null where they have none.
     * @param  list<Permission>  $permissionsHeld  The permissions they hold apart from any one record, in the catalogue's order: what their roles give, for every record or within a limit, whether or not the roles count now, and what they hold by their standing. Nothing a relationship to one record gives, and no role or limit named. For a personal token its person narrowed, only those of the areas it was given, and what only a role gives only where it was given the admin work.
     * @param  ?PublicId  $clientId  The client it was issued to; null for a personal token.
     * @param  ?PublicId  $personalTokenId  The personal token it is; null for a client's token.
     * @param  list<TokenScope>  $scopes  Its scopes: everything, a link's or a hand-over's own, or the entries its person chose for a personal token.
     * @param  \DateTimeInterface  $issuedAt  When it was issued.
     * @param  \DateTimeInterface  $expiresAt  When it runs out.
     * @param  ?PublicId  $signInSessionId  Its sign-in session; null for a personal token.
     * @param  list<FactorProof>  $factors  When and how each factor was last proven in that session.
     * @param  bool  $rolePowersLive  Whether the person's roles count now. For a browser's token they do for a set time after the second factor was last proven, and for a shorter time idle (SEC-21); for a personal token, while the person has a second factor set up, with no end.
     * @param  ?\DateTimeInterface  $rolePowersUntil  When they stop counting unless the second factor is given again.
     * @param  bool  $teaching  Whether the person is an instructor of a class that is coming up or under way, or whose attendance is not submitted, so the member's menu offers Teaching. Worked out when asked.
     * @param  bool  $schedulesClasses  Whether the person is on the list of instructors of a course that is not retired, so may schedule a class of it, and the member's menu offers Teaching with Schedule a class. Worked out when asked.
     * @param  bool  $onFamilyAccount  Whether the person is on a family account now, as its payer or one of its people, so the member's menu offers Family account. Worked out when asked.
     * @param  bool  $member  Whether the person holds a membership in good standing or in grace now, so the member's menu offers Teaching to them (POR-12). The person's own standing, whatever the token's scope. Worked out when asked.
     * @param  bool  $hasPhoto  Whether the person has a picture, the photo they gave or their Gravatar, the one readPersonPhoto gives them, so the header shows it. As the person's own read gives it to them. Worked out when asked.
     * @param  ?\DateTimeInterface  $photoKeptAt  When the picture on file now was kept, so an address of it changes when it does; null where they have none. As the person's own read gives it to them. Worked out when asked.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (R577). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<CurrentTokenInclude>  $includable  Every include this caller may be given for this token, asked for or not, one that waits among them (R579). Given only by a read that sent `include`.
     * @param  ?list<CurrentTokenInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them: by the second factor while their roles' powers are not live, or by a reauthentication (R579). Given only by a read that sent `include`.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[References('person')] public Reference $person,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Format(StringFormat::Email)] public ?string $signInAddress,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public array $permissionsHeld,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public ?PublicId $clientId,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public ?PublicId $personalTokenId,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public array $scopes,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public \DateTimeInterface $issuedAt,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public \DateTimeInterface $expiresAt,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public ?PublicId $signInSessionId,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public array $factors,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public bool $rolePowersLive,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $rolePowersUntil,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public bool $teaching,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public bool $schedulesClasses,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public bool $onFamilyAccount,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public bool $member,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public bool $hasPhoto,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $photoKeptAt,
        /** @var array<string, object> */
        #[Visibility(VisibilityClass::Private)] #[IncludeDependent(CurrentTokenInclude::class)] public ?array $included = null,
        /** @var list<CurrentTokenInclude> */
        #[Visibility(VisibilityClass::Private)] #[IncludeDependent(CurrentTokenInclude::class)] public ?array $includable = null,
        /** @var list<CurrentTokenInclude> */
        #[Visibility(VisibilityClass::Private)] #[IncludeDependent(CurrentTokenInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The token with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::recordIncludes($included->includable),
            'includeWaiting' => self::recordIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of a token among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<CurrentTokenInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof CurrentTokenInclude));
    }

    /**
     * The person the token stands for.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->person->id;
    }
}
