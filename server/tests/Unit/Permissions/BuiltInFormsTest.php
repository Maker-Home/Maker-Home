<?php

declare(strict_types=1);

namespace Tests\Unit\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\Verb;
use App\Enums\Permissions\BuiltInHolder;
use App\Http\Middleware\CheckPermission;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractFrame;
use App\Support\Permissions\RoutePermission;
use PHPUnit\Framework\TestCase;
use Tests\Support\Permissions\BuiltInRows;
use Tests\Support\Permissions\FormSamples;

/**
 * Every permission the design's catalogue marks built in can be declared by a form of the route
 * (docs/design.md API-10, PRM-15): for each, a route built in alone or as well for its holders, as the catalogue
 * names them, reads back as that key built in for those holders. A holder that is neither a relationship nor one of the other
 * holders, or a key the forms cannot reach, fails the row by its key.
 */
final class BuiltInFormsTest extends TestCase
{
    /** The method of each standard action. */
    private const array METHODS = ['view' => 'GET', 'create' => 'POST', 'edit' => 'PATCH', 'delete' => 'DELETE'];

    public function test_every_built_in_permission_of_the_catalogue_can_be_declared_by_a_form(): void
    {
        $router = FormSamples::router();
        $declarations = new OperationDeclarations(new RoutePermission(self::frame(), $router));
        $failures = [];
        $index = 0;
        foreach (BuiltInRows::ROWS as $key => $holders) {
            $declared = self::declaration($key, $holders, ++$index);
            if (is_string($declared)) {
                $failures[] = "{$key}: {$declared}";

                continue;
            }
            [$method, $path, $forms, $expected] = $declared;
            $read = [];
            foreach ($forms as $way => $declaration) {
                $route = FormSamples::add($router, $method, "/{$way}{$path}", ucfirst(explode('.', $key)[0]).'\\Sample'.$index.ucfirst($way), [$declaration]);
                // The sample controllers are named by their class alone, and nothing calls them.
                $problems = array_values(array_filter($declarations->problems($route), static fn (string $problem): bool => ! str_contains($problem, 'single-action controller')));
                $operation = $problems === [] ? $declarations->read($route) : null;
                $read[$way] = $operation === null ? implode('; ', $problems) : "{$operation->builtInKey()} for ".json_encode($operation->builtInHolders());
                if ($operation !== null && [$operation->builtInKey(), $operation->builtInHolders()] === [$key, $expected]) {
                    continue 2;
                }
            }
            $failures[] = "{$key}: no form declares it; built in alone it is {$read['alone']}, and built in as well {$read['also']}";
        }

        $this->assertCount(146, BuiltInRows::ROWS);
        $this->assertSame([], $failures);
    }

    public function test_a_holder_no_form_can_name_fails_its_row(): void
    {
        $this->assertSame("the holder 'anyAdmin' is neither a relationship nor another holder", self::declaration('members.person.mine.view', 'own anyAdmin', 1));
        $this->assertSame('the action archive is neither a standard one nor a verb of the catalogue', self::declaration('access.tool.mine.archive', 'own', 1));
    }

    /**
     * The method and the path of a route that may ask a key, its two forms for the key's holders as the catalogue
     * names them, built in alone and built in as well, and the holders it must read back; or why no form can.
     *
     * @param  string  $key  The key.
     * @param  string  $holders  Whom it is built in for, apart by a space, a pair joined by `+`.
     * @param  int  $index  The row's place, which makes its path its own.
     * @return string|array{0: string, 1: string, 2: array{alone: string, also: string}, 3: list<string|array{forEach: array<string, string>}>}
     */
    private static function declaration(string $key, string $holders, int $index): string|array
    {
        $parts = explode('.', $key);
        $resource = $parts[1];
        $action = $parts[count($parts) - 1];
        $verb = Verb::tryFrom($action);
        if ($verb === null && ! isset(self::METHODS[$action])) {
            return "the action {$action} is neither a standard one nor a verb of the catalogue";
        }
        $path = "/samples{$index}/{sampleId}/people/{personId}/".($verb === null ? 'records' : 'records/'.$verb->value);
        $single = [];
        $each = [];
        foreach (explode(' ', $holders) as $holder) {
            $pair = explode('+', $holder);
            foreach ($pair as $one) {
                if (Relationship::tryFrom($one) === null && BuiltInHolder::tryFrom($one) === null) {
                    return "the holder '{$one}' is neither a relationship nor another holder";
                }
            }
            if (count($pair) === 2) {
                $each = ['sampleId' => Relationship::from($pair[0]), 'personId' => Relationship::from($pair[1])];
            } else {
                $single[] = Relationship::tryFrom($holder) ?? BuiltInHolder::from($holder);
            }
        }
        $forms = $each !== []
            ? ['alone' => CheckPermission::byPath(resource: $resource, onlyForEach: $each), 'also' => CheckPermission::byPath(resource: $resource, alsoForEach: $each)]
            : ['alone' => CheckPermission::byPath(resource: $resource, onlyFor: $single), 'also' => CheckPermission::byPath(resource: $resource, alsoFor: $single)];
        $expected = [
            ...array_map(static fn (Relationship|BuiltInHolder $holder): string => $holder->value, $single),
            ...($each !== [] ? [['forEach' => array_map(static fn (Relationship $relationship): string => $relationship->value, $each)]] : []),
        ];

        return [$verb === null ? self::METHODS[$action] : 'POST', $path, $forms, $expected];
    }

    /**
     * A frame with one tag for each area, named by it.
     */
    private static function frame(): ContractFrame
    {
        $tags = [];
        foreach (Area::cases() as $area) {
            $tags[$area->value] = ['area' => $area, 'title' => ucfirst($area->value), 'description' => ucfirst($area->value).'.'];
        }

        return new ContractFrame($tags);
    }
}
