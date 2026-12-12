<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\Catalogue\CredentialChange;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Enums\Permissions\BuiltInHolder;
use App\Http\Middleware\AlsoAsks;
use App\Support\Permissions\RoutePermission;

/**
 * What one operation declares on its route (docs/design.md API-10, API-4), read back by
 * {@see OperationDeclarations}: the four declarations every operation makes, and those it makes only
 * when they apply, first-party only, keeping its own transactions, a limit counted by target, a limit that
 * counts marked answers and an idempotency key it is refused without among them (API-10, API-13, SEC-7).
 */
final readonly class OperationDeclaration
{
    /**
     * @param  string  $operationId  The operation's id: its controller's name in lowerCamelCase.
     * @param  string  $controller  The controller's class.
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, as the route writes it, such as `api/v1/people/{personId}`.
     * @param  ?Permission  $permission  The permission it requires; null when it is public.
     * @param  RateLimitClass  $rateLimitClass  Its rate limit class.
     * @param  Reauthentication  $reauthentication  Whether it asks for a reauthentication.
     * @param  list<TokenScope>  $scopes  The scopes of token that include it; none when it is public.
     * @param  bool  $takesIdempotencyKey  Whether it answers a repeated `Idempotency-Key` with the first answer.
     * @param  list<RefusalCode>  $refusals  The refusals its own code can answer, beyond the layer's.
     * @param  ?int  $responseStatus  The status of its answer, when it is not 200 with a body or 204 without.
     * @param  bool  $ownRecordsOnly  Whether it acts only on the caller's own records, so a path that names
     *                                no record is not asked about every record.
     * @param  bool  $namesPathPerson  Whether it addresses the person its path names, so a caller who does not
     *                                 reach that person is refused at the records (R129), or asks private classes
     *                                 of the person a record of its path belongs to.
     * @param  list<VisibilityClass>  $pathPersonClasses  The private classes a caller must see of that person to
     *                                                    be answered at all; none where it asks none.
     * @param  bool  $firstParty  Whether only a first-party frontend's marked key may call it, so it is
     *                            refused to any other caller as missing `system.signIn.pass` (API-13).
     * @param  bool  $keepsOwnTransactions  Whether the layer opens no transaction around its code, which
     *                                      opens its own after it has counted and checked a secret (R97).
     * @param  ?CountedTarget  $rateLimitTarget  What its limit is also counted by, beside its source; null
     *                                           for none (SEC-7, R47).
     * @param  bool  $requiresIdempotencyKey  Whether it is refused without an `Idempotency-Key`, which it
     *                                        then always takes (API-4).
     * @param  bool  $asksEachRecord  Whether its own code asks the permission function of each record its
     *                                body names, for a permission a holding may be limited for, so a path
     *                                that names no record is not asked about every record (PRM-5).
     * @param  ?CredentialChange  $credentialChange  What it changes of how its caller's own person signs in,
     *                                               or the credential it makes, which shuts out a personal
     *                                               token and a key alone (PRM-14); null for none.
     * @param  bool  $countsMarkedResponses  Whether its rate limit step also counts as a failure an ordinary
     *                                       answer its code marks as one ({@see FailedResponse}), beside the
     *                                       refusals of a type that fails (SEC-7).
     * @param  ?string  $ifMatchOf  The name of the record whose version tag it takes in `If-Match`: a path
     *                              parameter, or the record's registered type; null where it takes none (API-26).
     * @param  ?NoIfMatch  $noIfMatch  Why a write takes no tag, where it declares that it takes none; null where
     *                                 it takes one, or declares neither.
     * @param  ?string  $permissionKey  The key it asks: for a form that names no key, the key worked out from the
     *                                  route, which may be no case of the catalogue; for a key named on the route,
     *                                  its value; null when it is public.
     * @param  ?string  $permissionForm  The form's word (`byPath`, `partOf`, `preview`, `allPermissions`); null
     *                                   for a route that names its key, or is public.
     * @param  list<string>  $builtInFor  Whom its built-in key is built in for, any one of whom is answered: the
     *                                    holders of `alsoFor` or `onlyFor`, each a relationship or `signedIn` or
     *                                    `goodStanding` ({@see BuiltInHolder}).
     * @param  array<string, string>  $builtInForEach  The relationship to each path parameter's record, by the
     *                                                 parameter, all of which a caller must stand in.
     * @param  bool  $builtInAlone  Whether it asks its built-in key alone, and nothing a role is given.
     * @param  list<string>  $alsoAsks  The keys its own code asks a second time, or that only a field, a report or a
     *                                  page of it reads ({@see AlsoAsks}).
     * @param  bool  $grantedInGoodStanding  Whether good standing gives the every-record key it asks, beside a role.
     * @param  array<string, list<string>>  $alsoAsksBuiltIn  Of the keys it also asks, each mine key that no path names
     *                                                        with whom it is built in for, by the key.
     * @param  bool  $builtInForFewer  Whether it is built in for fewer of its mine key's people than the key's other
     *                                 operations are (`fewerFor`): the key's holders are theirs, and this one names some.
     */
    public function __construct(
        public string $operationId,
        public string $controller,
        public string $method,
        public string $path,
        public ?Permission $permission,
        public RateLimitClass $rateLimitClass,
        public Reauthentication $reauthentication,
        public array $scopes,
        public bool $takesIdempotencyKey,
        public array $refusals,
        public ?int $responseStatus,
        public bool $ownRecordsOnly = false,
        public bool $namesPathPerson = false,
        public array $pathPersonClasses = [],
        public bool $firstParty = false,
        public bool $keepsOwnTransactions = false,
        public ?CountedTarget $rateLimitTarget = null,
        public bool $requiresIdempotencyKey = false,
        public bool $asksEachRecord = false,
        public ?CredentialChange $credentialChange = null,
        public bool $countsMarkedResponses = false,
        public ?string $ifMatchOf = null,
        public ?NoIfMatch $noIfMatch = null,
        public ?string $permissionKey = null,
        public ?string $permissionForm = null,
        public array $builtInFor = [],
        public array $builtInForEach = [],
        public bool $builtInAlone = false,
        public array $alsoAsks = [],
        public bool $grantedInGoodStanding = false,
        public array $alsoAsksBuiltIn = [],
        public bool $builtInForFewer = false,
    ) {}

    /**
     * The same declarations for an operation that addresses the person a record names, given only to a caller who
     * reaches that person as the list of people does (R129), as a path that names a person is declared: for a
     * person an id of its body names.
     */
    public function asAboutPerson(): self
    {
        return clone ($this, ['namesPathPerson' => true, 'pathPersonClasses' => []]);
    }

    /**
     * The key its built-in holders hold: the key it asks, where it is built in alone; the mine key beside it, where
     * it is built in as well; null where it is built in for nobody.
     */
    public function builtInKey(): ?string
    {
        if ($this->permissionKey === null || $this->builtInHolders() === []) {
            return null;
        }

        return $this->builtInAlone ? $this->permissionKey : RoutePermission::mineKeyOf($this->permissionKey);
    }

    /**
     * Whom its built-in key names: each holder any one of whom is answered, then, where a caller must stand in
     * several relationships at once, those as one holder `{"forEach": {…}}`.
     *
     * @return list<string|array{forEach: array<string, string>}>
     */
    public function builtInHolders(): array
    {
        return [...$this->builtInFor, ...($this->builtInForEach !== [] ? [['forEach' => $this->builtInForEach]] : [])];
    }

    /**
     * Who holds each key it declares, by the key: whether a role may be given it, and whom the code builds it in
     * for, in one order whatever order the route names them in. The key it asks is given by a role unless it is
     * built in alone, and is built in for good standing where good standing gives it; the mine key beside it,
     * where it is built in as well, is built in for its holders alone. One key has one set of holders, so every
     * operation that declares a key must say the same of it. A mine key it also asks, built in, is held as it says.
     *
     * @return array<string, array{roles: bool, builtIn: list<string|array{forEach: array<string, string>}>}>
     */
    public function holdersByKey(): array
    {
        $alsoBuiltIn = array_map(static fn (array $holders): array => ['roles' => false, 'builtIn' => $holders], $this->alsoAsksBuiltIn);
        if ($this->permissionKey === null) {
            return $alsoBuiltIn;
        }
        $named = array_values(array_unique($this->builtInFor));
        sort($named, SORT_STRING);
        $holders = [...$named, ...($this->builtInForEach !== [] ? [['forEach' => $this->builtInForEach]] : [])];
        if ($this->builtInAlone) {
            return [$this->permissionKey => ['roles' => false, 'builtIn' => $holders], ...$alsoBuiltIn];
        }
        $held = [$this->permissionKey => ['roles' => true, 'builtIn' => $this->grantedInGoodStanding ? [BuiltInHolder::GoodStanding->value] : []]];
        if ($holders !== []) {
            $held[RoutePermission::mineKeyOf($this->permissionKey)] = ['roles' => false, 'builtIn' => $holders];
        }

        return [...$held, ...$alsoBuiltIn];
    }

    /**
     * The mine key it names fewer people for than the key's other operations do (`fewerFor`); null where it does not.
     */
    public function fewerKey(): ?string
    {
        return $this->builtInForFewer && $this->permissionKey !== null && ! $this->builtInAlone ? RoutePermission::mineKeyOf($this->permissionKey) : null;
    }

    /**
     * Whether the operation is public: it requires no permission and consults no scope.
     */
    public function isPublic(): bool
    {
        return $this->permission === null && $this->permissionKey === null;
    }

    /**
     * The mine key it is open to beside its every-record key, where it is built in as well (`alsoFor`); null
     * where it is built in for nobody, or built in alone, when {@see $permission} is the key it asks.
     */
    public function minePermission(): ?Permission
    {
        $key = $this->builtInAlone ? null : $this->builtInKey();

        return $key === null || $key === $this->permissionKey ? null : Permission::tryFrom($key);
    }

    /**
     * The keys it asks, in the order the steps ask them: its permission, then the mine key it is open to beside it.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return array_values(array_filter([$this->permission, $this->minePermission()], static fn (?Permission $permission): bool => $permission !== null));
    }

    /**
     * Whether a caller who would be given the permission only through a relationship or a limited holding must be
     * refused when the path names no record, and asked the every-record key alone: the operation is built in for
     * someone, or a holding of its key may be limited (PRM-5), and it neither acts on the caller's own records alone
     * nor says that its own code asks each record.
     */
    public function asksForEveryRecord(): bool
    {
        return $this->permission !== null
            && ($this->builtInHolders() !== [] || $this->permission->mayBeLimitedTo() !== [])
            && ! $this->ownRecordsOnly && ! $this->asksEachRecord;
    }

    /**
     * Whether a reauthentication may be asked for the operation (docs/design.md SEC-59): one it declares,
     * or, for one that declares none, a recent one its own code asks in some cases, which it declares by
     * listing `reauthenticationNeeded` among its own refusals. What is given for it is a recent
     * reauthentication.
     */
    public function mayAskReauthentication(): bool
    {
        return $this->reauthentication !== Reauthentication::None || $this->asksRecentInSomeCases();
    }

    /**
     * Whether the operation declares no reauthentication on its route and asks a recent one in its own
     * code in some cases, which it declares by listing `reauthenticationNeeded` among its own refusals.
     */
    public function asksRecentInSomeCases(): bool
    {
        return $this->reauthentication === Reauthentication::None && in_array(RefusalCode::ReauthenticationNeeded, $this->refusals, true);
    }

    /**
     * Every refusal the operation can answer, the one list the contract, the answer check and the log of
     * an undeclared refusal read: the API layer's own, for every operation (a malformed request, a
     * credential sent that is unknown or ended, a blocked address, a request too large, a rate limit, an
     * unexpected failure, the server unable to answer, and a key from outside its allowed networks; and for
     * the three calls taken over plain HTTP, a request there that is not legacy hardware's), for what it declares (a record its path names, an
     * idempotency key and the refusal of a call without one where it requires one, a permission and its
     * scopes, a reauthentication, a record's version tag missing or stale, and the record then not found), and
     * its own. A first-party operation
     * can also be refused as missing the mark, whatever its permission, and one that takes the person's
     * token beside the key as having a browser that is not signed in to the session the token names.
     *
     * @return list<RefusalCode>
     */
    public function answerableRefusals(): array
    {
        $codes = [RefusalCode::InvalidArgument, RefusalCode::NoCredential];
        if (! $this->isPublic()) {
            array_push($codes, RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes, RefusalCode::SecondFactorNeeded);
        } elseif ($this->firstParty) {
            $codes[] = RefusalCode::PermissionMissing;
        }
        if ($this->firstParty && ! $this->isPublic()) {
            $codes[] = RefusalCode::SignInNeeded;
        }
        if ($this->reauthentication !== Reauthentication::None) {
            $codes[] = RefusalCode::ReauthenticationNeeded;
        }
        array_push($codes, RefusalCode::AddressBlocked, RefusalCode::AddressNotAllowed);
        if (PlainHttp::isOne($this->method, '/'.$this->path)) {
            $codes[] = RefusalCode::HttpsRequired;
        }
        if (str_contains($this->path, '{')) {
            $codes[] = RefusalCode::NotFound;
        }
        if ($this->requiresIdempotencyKey) {
            $codes[] = RefusalCode::IdempotencyKeyNeeded;
        }
        if ($this->takesIdempotencyKey) {
            array_push($codes, RefusalCode::IdempotencyKeyReused, RefusalCode::IdempotencyKeyInFlight);
        }
        if ($this->ifMatchOf !== null) {
            if (! in_array(RefusalCode::NotFound, $codes, true)) {
                $codes[] = RefusalCode::NotFound;
            }
            array_push($codes, RefusalCode::IfMatchNeeded, RefusalCode::ChangedSinceRead);
        }
        array_push($codes, RefusalCode::RequestTooLarge, RefusalCode::OverLimit, RefusalCode::Unexpected, RefusalCode::Unavailable);
        foreach ($this->refusals as $code) {
            if (! in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }
}
