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
 * A personal token its person narrowed reaches exactly the operations whose declared scopes it holds, and every other
 * operation refuses it `scopeExcludes`, whatever its person may do, read from the contract's `x-scopes` for every
 * operation (API-18, API-24).
 *
 * The walk loads the whole sample set and asks every operation some thirty times, so it is in the group slow. It holds
 * a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules` runs for a
 * change that adds an operation, a kit component or a permission, and the nightly runs.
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
     * contract: its built-in holders are all ones a role makes.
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
