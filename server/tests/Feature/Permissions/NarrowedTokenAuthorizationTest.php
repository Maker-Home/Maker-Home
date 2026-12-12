<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Support\Api\OperationDeclarations;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Permissions\Holders\HolderAsker;
use Tests\Support\Permissions\Holders\HolderWorldTestCase;

/**
 * A personal token its person narrowed reaches exactly the operations whose declared scopes it holds, and every
 * other operation refuses it `scopeExcludes`, whatever its person may do (docs/design.md API-18, API-24): each
 * token here is the system admin's, who may do everything. Every operation that declares a scope (`x-scopes`; a
 * public operation lists none and consults none) is asked by a token narrowed to each area's entry of the choice,
 * with the admin work and without it, and by one narrowed to the admin work alone. What it should answer is read
 * from the declarations alone:
 *
 * - a token that holds a scope the route declares itself (`CheckScope::using()`) is let past the step for scopes;
 *   but the admin work, which is a person's roles in the areas the token is also given (the catalogue's
 *   `rolePowers`), reaches by itself only an operation that asks no permission of an area (no `x-permission`), and
 *   elsewhere counts only beside an entry of the operation's area;
 * - otherwise, where a token's choice decides the operation (it asks a permission, takes the scope everything,
 *   and neither is first-party nor changes a credential), a token that holds an entry the contract adds for it by
 *   its permission's area and method is let past, with the admin work where the operation asks it: unless it is
 *   built in for someone a role does not make (`x-builtIn`: anyone but `taskListRole`, `agreementManager`,
 *   `certificationSteward` and `student`);
 * - every other token is refused `scopeExcludes`.
 *
 * An operation only a first-party frontend may call refuses every other caller before its scope, and is not
 * asked. The call carries no body and no tag: the step for scopes stands before the path's records and the
 * input, so it judges such a call as any other, and an operation let past it is answered anything but
 * `scopeExcludes`.
 *
 * It loads the whole sample set and asks every operation some thirty times, so it is in the group slow.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
#[Group('slow')]
final class NarrowedTokenAuthorizationTest extends HolderWorldTestCase
{
    /** The relationships only a role, a certification or an instructor's work gives, which do not spare the admin work. */
    private const array BY_ROLE = [Relationship::TaskListRole, Relationship::AgreementManager, Relationship::CertificationSteward, Relationship::Student];

    public function test_a_narrowed_token_reaches_exactly_the_operations_whose_declared_scopes_it_holds(): void
    {
        $askers = [];
        foreach ($this->world() as $asker) {
            if ($asker->type === HolderAsker::OPERATION) {
                $askers[$asker->operationId] = $asker;
            }
        }
        $entries = array_values(array_filter(TokenScope::cases(), static fn (TokenScope $scope): bool => $scope->isChoice() && $scope !== TokenScope::RolePowers));
        $choices = ['rolePowers' => [TokenScope::RolePowers]];
        foreach ($entries as $entry) {
            $choices[$entry->value.'+rolePowers'] = [$entry, TokenScope::RolePowers];
            $choices[$entry->value] = [$entry];
        }
        $tokens = array_map(fn (array $scopes): array => [$this->callers()->narrowed($scopes), array_map(static fn (TokenScope $scope): string => $scope->value, $scopes)], $choices);
        $routeScopes = $this->routeScopes();
        $wrong = [];
        $asked = 0;
        foreach ($this->contractOperations() as $operationId => $operation) {
            $declared = array_values(array_map('strval', (array) ($operation['x-scopes'] ?? [])));
            if ($declared === [] || ($operation['x-firstParty'] ?? false) === true) {
                continue;
            }
            $asker = $askers[$operationId] ?? null;
            if ($asker === null) {
                // Every operation is an asker, unless `MH_HOLDERS_ONLY` names some alone.
                $this->assertNotFalse(getenv('MH_HOLDERS_ONLY'), "The operation {$operationId} is no asker.");

                continue;
            }
            $values = [];
            foreach ($asker->parameters() as $parameter) {
                $values[$parameter] = self::noRecord($parameter);
            }
            $asked++;
            $own = $routeScopes[$operationId] ?? throw new \LogicException("The operation {$operationId} has no route.");
            $added = self::decided($operation) ? array_values(array_diff($declared, $own)) : [];
            $byRoute = isset($operation['x-permission']) ? array_values(array_diff($own, [TokenScope::RolePowers->value])) : $own;
            $adminWork = self::asksAdminWork($operation);
            foreach ($tokens as $name => [$token, $held]) {
                $reaches = array_intersect($held, $byRoute) !== [] || (array_intersect($held, $added) !== [] && (! $adminWork || in_array(TokenScope::RolePowers->value, $held, true)));
                $answer = $this->bareAs($asker, $token, $values)['answer'];
                if (str_starts_with($answer, 'thrown:') || ($answer === '403:scopeExcludes') === $reaches) {
                    $wrong[] = $operationId.' | '.$name.' | '.$answer.' | '.($reaches ? 'reaches' : 'refused').' by '.json_encode($own).' and '.json_encode($added).($adminWork ? ' with the admin work' : '');
                }
            }
        }

        $this->assertGreaterThan(400, $asked, 'The operations that declare a scope were found.');
        $this->assertSame([], $wrong, 'Each narrowed token answered otherwise than its declared scopes say: operation | token | answer | expected.');
    }

    /**
     * Whether a narrowed token's choice decides an operation, read from the contract: it asks a permission (one a
     * role is given, or its built-in key alone), takes the scope everything, and neither is first-party nor changes
     * a credential.
     *
     * @param  array<string, mixed>  $operation  The operation's entry.
     */
    private static function decided(array $operation): bool
    {
        return ($operation['x-permission'] ?? null) !== 'public' && (isset($operation['x-permission']) || isset($operation['x-builtIn']))
            && in_array(TokenScope::Everything->value, (array) ($operation['x-scopes'] ?? []), true)
            && ! isset($operation['x-credentialChange']) && ($operation['x-firstParty'] ?? false) !== true;
    }

    /**
     * Whether an operation a token's choice decides asks for the admin work beside its area, read from the
     * contract: it is built in for nobody a role does not make.
     *
     * @param  array<string, mixed>  $operation  The operation's entry.
     */
    private static function asksAdminWork(array $operation): bool
    {
        $builtIn = (array) ($operation['x-builtIn'] ?? []);
        $holders = [...array_map('strval', (array) ($builtIn['for'] ?? [])), ...array_map('strval', array_values((array) ($builtIn['forEach'] ?? [])))];
        $byRole = array_map(static fn (Relationship $relationship): string => $relationship->value, self::BY_ROLE);

        return array_diff($holders, $byRole) === [];
    }

    /**
     * The scopes each operation's route declares itself, by operation, read from its declarations.
     *
     * @return array<string, list<string>>
     */
    private function routeScopes(): array
    {
        $declarations = $this->app->make(OperationDeclarations::class);
        $found = [];
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if ($declarations->isOperation($route)) {
                $declared = $declarations->read($route);
                $found[$declared->operationId] = array_map(static fn (TokenScope $scope): string => $scope->value, $declared->scopes);
            }
        }

        return $found;
    }
}
