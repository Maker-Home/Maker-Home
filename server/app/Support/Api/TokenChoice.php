<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Permissions\BuiltInHolder;
use App\Http\Middleware\CheckScope;
use App\Support\Refusal;

/**
 * The choice a person makes for a personal token as it is made (docs/design.md API-18, API-24, PRM-11):
 * the one place that says whether a narrowed token reaches what a permission gives, so the scope step and
 * every service that offers or gives what an operation would ask the same question here and nowhere else.
 *
 * A token is narrowed when every scope it carries is an entry of the choice ({@see TokenScope::isChoice()}).
 * What it reaches follows from what an operation declares and nothing else: the area of its permission, and
 * whether it changes (any method but GET) or only reads. A changing entry includes its area's reading. A
 * permission that only a role or a certification gives (no relationship gives it but `taskListRole`,
 * `agreementManager` or `certificationSteward`, and it is not held in good standing) also asks for the entry of
 * the person's admin work. Every other credential is not narrowed: a
 * token of everything is its person whole, a link's token and a hand-over's are held to the scopes an
 * operation declares, and a key alone consults no scope.
 *
 * The choice only narrows: what the token reaches is still asked of the one permission function for its
 * person at each call, so an entry for something the person cannot do now gives nothing.
 */
final readonly class TokenChoice
{
    /**
     * Whether a caller's credential reaches what a permission gives, where the scopes named include it
     * (everything, where none is named): a token that holds one of them, and a caller with no token; and a
     * narrowed token, where everything is among them and its choice includes the permission's area for
     * reading or changing, with the admin work where only a role or a certification gives the permission.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation, or what is offered, asks.
     * @param  bool  $changes  Whether it changes, and does not only read.
     * @param  TokenScope  ...$declared  The scopes that include it, as its operation declares them.
     */
    public static function admits(Caller $caller, Permission $permission, bool $changes, TokenScope ...$declared): bool
    {
        $declared = $declared === [] ? [TokenScope::Everything] : array_values($declared);
        if (CheckScope::admits($caller, $declared)) {
            return true;
        }

        return self::isNarrowed($caller) && in_array(TokenScope::Everything, $declared, true) && self::refusal($caller, $permission, $changes) === null;
    }

    /**
     * Why a narrowed token does not reach what a permission gives, or null where it does and for every
     * caller that is not a narrowed token.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation asks.
     * @param  bool  $changes  Whether it changes, and does not only read.
     * @param  bool  $hasStudents  Whether the token's person has students now: a permission the relationship `student` gives as well as a role is then reached without the admin work, through that relationship alone.
     */
    public static function refusal(Caller $caller, Permission $permission, bool $changes, bool $hasStudents = false): ?Refusal
    {
        return self::refusalAsking($caller, $permission, $changes, self::needsRolePowers($permission) && ! ($hasStudents && self::isGrantedToStudents($permission)));
    }

    /**
     * Why a narrowed token does not reach an operation, as the step for scopes asks it, or null where it does and for
     * every caller that is not a narrowed token: the area of its permission, and the admin work unless the operation
     * is built in for someone a role does not make, read from what the operation declares and not from the other
     * operations of its resource ({@see self::operationNeedsRolePowers()}).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  OperationDeclaration  $declared  The operation, which asks a permission.
     * @param  bool  $hasStudents  Whether the token's person has students now: an operation built in for the relationship `student` is then reached without the admin work, through that relationship alone.
     *
     * @throws \LogicException When the operation asks no permission.
     */
    public static function operationRefusal(Caller $caller, OperationDeclaration $declared, bool $hasStudents = false): ?Refusal
    {
        $permission = $declared->permission ?? throw new \LogicException("{$declared->operationId} asks no permission, so no token's choice decides it.");

        return self::refusalAsking($caller, $permission, $declared->method !== 'GET', self::operationNeedsRolePowers($declared) && ! ($hasStudents && self::isOperationGrantedToStudents($declared)));
    }

    /**
     * The refusal of {@see self::refusal()} and {@see self::operationRefusal()}, once whether the admin work is asked
     * is known.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is asked, whose area the token must be given.
     * @param  bool  $changes  Whether it changes, and does not only read.
     * @param  bool  $rolePowers  Whether the admin work is asked beside the area.
     */
    private static function refusalAsking(Caller $caller, Permission $permission, bool $changes, bool $rolePowers): ?Refusal
    {
        if (! self::isNarrowed($caller)) {
            return null;
        }
        $entry = self::entryFor($permission, $changes);
        $held = in_array($entry, $caller->scopes, true) || (! $changes && in_array(self::entryFor($permission, true), $caller->scopes, true));
        if (! $held) {
            return new Refusal(
                RefusalCode::ScopeExcludes,
                'This token was not given '.self::name($entry).'. Make a new token that includes it.',
                "The token's scopes do not include {$entry->value}, which this operation needs (API-24).",
            );
        }
        if ($rolePowers && ! in_array(TokenScope::RolePowers, $caller->scopes, true)) {
            return new Refusal(
                RefusalCode::ScopeExcludes,
                'This token was not given '.self::name(TokenScope::RolePowers).'. Make a new token that includes it.',
                "The token's scopes do not include rolePowers, which this operation needs beside {$entry->value} (API-24).",
            );
        }

        return null;
    }

    /**
     * Whether a narrowed token is given anything of a permission's area, with the admin work where only a
     * role or a certification gives the permission: what it lists among the permissions it holds. True for every caller that is
     * not a narrowed token.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    public static function isGrantedInArea(Caller $caller, Permission $permission): bool
    {
        return self::refusal($caller, $permission, false) === null;
    }

    /**
     * Whether a narrowed token is given anything of a permission's area, reading or changing, whatever the
     * admin work: where what is read is gathered from several areas behind one operation, each part is
     * asked here, and the part's own check asks what the person may see. True for every caller that is not
     * a narrowed token.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission of the part.
     */
    public static function isGrantedInAreaOf(Caller $caller, Permission $permission): bool
    {
        return self::areaRefusal($caller, $permission) === null;
    }

    /**
     * Why a narrowed token is given nothing of a permission's area, naming the area's reading, or null where
     * it is given it and for every caller that is not a narrowed token ({@see isGrantedInAreaOf()}).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission of the part.
     */
    public static function areaRefusal(Caller $caller, Permission $permission): ?Refusal
    {
        if (! self::isNarrowed($caller) || in_array(self::entryFor($permission, false), $caller->scopes, true) || in_array(self::entryFor($permission, true), $caller->scopes, true)) {
            return null;
        }
        $entry = self::entryFor($permission, false);

        return new Refusal(
            RefusalCode::ScopeExcludes,
            'This token was not given '.self::name($entry).'. Make a new token that includes it.',
            "The token's scopes do not include {$entry->value}, which what was asked needs (API-24).",
        );
    }

    /**
     * Whether the caller is a narrowed token: a token every scope of which is an entry of the choice.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public static function isNarrowed(Caller $caller): bool
    {
        return $caller->scopes !== [] && array_filter($caller->scopes, static fn (TokenScope $scope): bool => ! $scope->isChoice()) === [];
    }

    /**
     * The entry an operation falls into by its permission and whether it changes.
     *
     * @param  Permission|string  $permission  The permission it declares, or its key, which may be one the catalogue
     *                                         the process loaded does not hold yet: its area is its first word.
     * @param  bool  $changes  Whether it changes: any method but GET.
     */
    public static function entryFor(Permission|string $permission, bool $changes): TokenScope
    {
        return TokenScope::entry($permission instanceof Permission ? $permission->area() : Area::from(explode('.', $permission)[0]), $changes);
    }

    /**
     * The entries that include an operation: its own, and for a read the entry for changing its area too.
     * The entry of the admin work, which a permission only a role or a certification gives asks beside them, is not one of them.
     *
     * @param  Permission|string  $permission  The permission it declares, or its key ({@see self::entryFor()}).
     * @param  bool  $changes  Whether it changes.
     * @return list<TokenScope>
     */
    public static function entriesIncluding(Permission|string $permission, bool $changes): array
    {
        return $changes ? [self::entryFor($permission, true)] : [self::entryFor($permission, false), self::entryFor($permission, true)];
    }

    /**
     * Whether only a person's roles or certifications give a permission to a person who has no students: no
     * relationship gives it but `taskListRole`, `agreementManager` and `certificationSteward`, which only a role or a
     * certification held gives, and `student`, which only an instructor holds, and nobody holds it by being in good
     * standing. A resource's keys are read together: an every-record key is read with the people its mine twin is
     * built in for, which are the people the operations of the resource name (one key, one set of holders).
     *
     * @param  Permission  $permission  The permission.
     */
    public static function needsRolePowers(Permission $permission): bool
    {
        $mine = $permission->isMine() ? $permission : $permission->mine();

        return ! $permission->grantedInGoodStanding() && ! ($mine?->builtInForHolder(BuiltInHolder::GoodStanding->value) ?? false)
            && array_filter(self::builtInRelationshipsOf($permission), static fn (Relationship $relationship): bool => ! in_array($relationship, [Relationship::TaskListRole, Relationship::AgreementManager, Relationship::CertificationSteward, Relationship::Student], true)) === [];
    }

    /**
     * Whether an operation asks the admin work of a narrowed token beside its area, read from what it declares: it does
     * unless it is built in for a member in good standing, for any person signed in, or for a relationship other than
     * `taskListRole`, `agreementManager`, `certificationSteward` and `student`, which only a role, a certification or an
     * instructor's work gives (docs/design.md section 6). An operation that asks an every-record key alone asks it,
     * whoever another operation of its resource is built in for.
     *
     * @param  OperationDeclaration  $declared  The operation.
     */
    public static function operationNeedsRolePowers(OperationDeclaration $declared): bool
    {
        if ($declared->grantedInGoodStanding) {
            return false;
        }
        $byRole = [Relationship::TaskListRole->value, Relationship::AgreementManager->value, Relationship::CertificationSteward->value, Relationship::Student->value];

        return array_diff([...$declared->builtInFor, ...array_values($declared->builtInForEach)], $byRole) === [];
    }

    /**
     * Whether an operation is built in for the relationship `student`, so that a person with students reaches it
     * without the admin work.
     *
     * @param  OperationDeclaration  $declared  The operation.
     */
    public static function isOperationGrantedToStudents(OperationDeclaration $declared): bool
    {
        return in_array(Relationship::Student->value, [...$declared->builtInFor, ...array_values($declared->builtInForEach)], true);
    }

    /**
     * Whether the relationship `student` gives a permission, so that a person with students reaches them by it
     * without the admin work.
     *
     * @param  Permission  $permission  The permission.
     */
    public static function isGrantedToStudents(Permission $permission): bool
    {
        return in_array(Relationship::Student, self::builtInRelationshipsOf($permission), true);
    }

    /**
     * The relationships a resource's mine key is built in for, read for one of its keys: a mine key's own, or an
     * every-record key's mine twin's; none where it has no mine twin.
     *
     * @param  Permission  $permission  The key.
     * @return list<Relationship>
     */
    public static function builtInRelationshipsOf(Permission $permission): array
    {
        return ($permission->isMine() ? $permission : $permission->mine())?->builtInRelationships() ?? [];
    }

    /**
     * Whether an operation's credential is decided by a narrowed token's choice: it asks a permission, takes
     * the scope everything, is not first-party, and does not change how its caller signs in or make a
     * credential, which no personal token does.
     *
     * @param  OperationDeclaration  $declared  The operation.
     */
    public static function decides(OperationDeclaration $declared): bool
    {
        return $declared->permissionKey !== null && ! $declared->firstParty && $declared->credentialChange === null
            && in_array(TokenScope::Everything, $declared->scopes, true);
    }

    /**
     * The entries of a choice as they are kept: each once, in the catalogue's order, a reading entry left out
     * where its area's changing entry is chosen.
     *
     * @param  list<TokenScope>  $chosen  The entries chosen.
     * @return list<TokenScope>
     */
    public static function kept(array $chosen): array
    {
        return array_values(array_filter(TokenScope::cases(), static fn (TokenScope $scope): bool => in_array($scope, $chosen, true)
            && ! ($scope->area() !== null && ! $scope->changes() && in_array(TokenScope::entry($scope->area(), true), $chosen, true))));
    }

    /**
     * An entry of the choice in words, as a refusal names it: "Money: read and change", or "your admin work".
     *
     * @param  TokenScope  $entry  An entry of the choice.
     */
    public static function name(TokenScope $entry): string
    {
        $area = $entry->area();
        if (! $area instanceof Area) {
            return 'your admin work';
        }

        return ucfirst($area->value).($entry->changes() ? ': read and change' : ': read');
    }
}
