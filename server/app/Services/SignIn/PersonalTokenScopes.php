<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\Permissions\StatusPermissions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\SignIn\MakePersonalTokenRequest;
use App\Models\People\Person;
use App\Services\Permissions\RoleGrantReader;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\TokenChoice;
use App\Support\Refusal;
use Illuminate\Routing\Router;

/**
 * What a person may choose for a personal token as they make it (docs/design.md API-18, API-24): everything
 * they can do, or entries of the choice, each offered only where the person could use it now.
 *
 * An entry for an area is usable where some operation that falls into it ({@see TokenChoice}) asks a
 * permission the person holds apart from any one record (through a role or a certification, whole or limited, or by being in
 * good standing) or one a relationship gives them to their own records or the records of the people they act
 * for (any but `scopeSubject`, which only a link's token holds, and `taskListRole`, which only a role gives). The
 * entry of the admin work is usable by a person who holds a role, or a certification that gives a permission. The operations are read once, from the
 * routes, by what they declare, so an operation added later counts by its declaration alone.
 */
final class PersonalTokenScopes
{
    /**
     * The entries some operation falls into, each with the permissions of those operations.
     *
     * @var ?array<string, list<Permission>>
     */
    private ?array $permissionsByEntry = null;

    /**
     * @param  Router  $router  The routes, each operation's declarations read from it.
     * @param  OperationDeclarations  $operations  Reads what each operation declares.
     * @param  RoleGrantReader  $holdings  What the person's roles and certifications give.
     * @param  StatusPermissions  $standing  What the person holds by their standing.
     * @param  PersonalTokenScopesColumn  $column  Whether a token's record keeps its choice yet.
     */
    public function __construct(
        private readonly Router $router,
        private readonly OperationDeclarations $operations,
        private readonly RoleGrantReader $holdings,
        private readonly StatusPermissions $standing,
        private readonly PersonalTokenScopesColumn $column,
    ) {}

    /**
     * Every value a person may choose, everything first and then the entries in the catalogue's order, each
     * with whether the person could use it now.
     *
     * @param  Person  $person  The person the token would be for.
     * @return array<string, bool> Whether each is usable, by its value.
     */
    public function usable(Person $person): array
    {
        $holdings = $this->holdings->of($person->id);
        $byStanding = $this->standing->listGrantedByStatus($person);
        $held = static fn (Permission $permission): bool => $holdings->gives($permission) || $holdings->givesWithin($permission) !== []
            || in_array($permission, $byStanding, true)
            || array_filter(TokenChoice::builtInRelationshipsOf($permission), static fn (Relationship $relationship): bool => $relationship !== Relationship::ScopeSubject && $relationship !== Relationship::TaskListRole && $relationship !== Relationship::AgreementManager && $relationship !== Relationship::CertificationSteward) !== [];
        $usable = [TokenScope::Everything->value => true];
        foreach (self::entries() as $entry) {
            $usable[$entry->value] = $entry === TokenScope::RolePowers
                ? $holdings->holdsAnySource()
                : array_filter($this->permissionsOf($entry), $held) !== [];
        }

        return $usable;
    }

    /**
     * The scopes a token is made with from what the person chose: everything where nothing was chosen, or
     * the entries kept as {@see TokenChoice::kept()} says; or why the choice is refused.
     *
     * @param  Person  $person  The person the token is for.
     * @param  ?list<TokenScope>  $chosen  What was chosen; null where nothing was sent.
     * @return list<TokenScope>|Refusal A refusal with code `permissionNotHeld` for an entry the person could
     *                                  not use now, or `unavailable` for a narrowed token while its column is
     *                                  pending.
     */
    public function chosen(Person $person, ?array $chosen): array|Refusal
    {
        // The input holds everything alone ({@see MakePersonalTokenRequest}).
        if ($chosen === null || in_array(TokenScope::Everything, $chosen, true)) {
            return [TokenScope::Everything];
        }
        $usable = $this->usable($person);
        foreach (TokenScope::cases() as $entry) {
            if (in_array($entry, $chosen, true) && ! ($usable[$entry->value] ?? false)) {
                return self::notUsable($entry);
            }
        }
        if (! $this->column->isThere()) {
            return new Refusal(RefusalCode::Unavailable, 'You can\'t limit what a token can do yet. Please try again later.', 'The migration that adds sign_in_sessions.scopes is pending.');
        }

        return TokenChoice::kept($chosen);
    }

    /**
     * The entries of the choice, in the catalogue's order.
     *
     * @return list<TokenScope>
     */
    public static function entries(): array
    {
        return array_values(array_filter(TokenScope::cases(), static fn (TokenScope $scope): bool => $scope->isChoice()));
    }

    /**
     * The refusal of an entry the person could not use now, saying which and why.
     *
     * @param  TokenScope  $entry  The entry.
     */
    private static function notUsable(TokenScope $entry): Refusal
    {
        $area = $entry->area();
        $message = $area instanceof Area
            ? 'You can\'t give a token '.TokenChoice::name($entry).', because you can\'t '.($entry->changes() ? 'change ' : 'read ').($area === Area::System ? 'the system' : $area->value).' yourself.'
            : 'You can\'t give a token admin work, because you hold no role.';

        return new Refusal(
            RefusalCode::PermissionNotHeld,
            $message,
            "The person could not use {$entry->value} now: no operation it includes is open to them (API-18).",
            ['scopes' => $message],
        );
    }

    /**
     * The permissions of the operations that fall into an entry.
     *
     * @param  TokenScope  $entry  An entry for an area.
     * @return list<Permission>
     */
    private function permissionsOf(TokenScope $entry): array
    {
        if ($this->permissionsByEntry === null) {
            $this->permissionsByEntry = [];
            foreach ($this->router->getRoutes()->getRoutes() as $route) {
                if (! $this->operations->isOperation($route)) {
                    continue;
                }
                $declared = $this->operations->read($route);
                if (TokenChoice::decides($declared) && $declared->permission !== null) {
                    $key = TokenChoice::entryFor($declared->permission, $declared->method !== 'GET')->value;
                    $this->permissionsByEntry[$key][] = $declared->permission;
                }
            }
        }

        return $this->permissionsByEntry[$entry->value] ?? [];
    }
}
