<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Services\Ledger\PayerSight;
use App\Support\Api\OperationDeclarations;
use Illuminate\Routing\Router;
use Tests\TestCase;

/**
 * An operation about the person its path names declares every class of that person its own code asks
 * (docs/design.md SEC-10, R129): the step that resolves the path judges an id of none by what the route declares,
 * asking the caller for every record the operation's keys and the key that shows each class declared, so a class
 * the code asks whose key is none of those is asked of a person who exists and not of an id of none, and the two
 * are told apart by a caller who does not hold it. The code asks a class where its controller refuses naming it,
 * or asks the ledger's sight of a payer, which needs the payer's money and name.
 */
final class PathPersonClassesDeclaredTest extends TestCase
{
    public function test_every_class_a_controller_asks_of_its_paths_person_is_declared_on_its_route(): void
    {
        $operations = $this->app->make(OperationDeclarations::class);
        $wrong = [];
        $checked = 0;
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            $controller = $route->getControllerClass();
            if ($controller === null || ! str_starts_with($controller, 'App\\Http\\Controllers\\Api\\') || ! class_exists($controller)) {
                continue;
            }
            $declared = $operations->read($route);
            if ($declared->isPublic() || (! $declared->namesPathPerson && ! in_array('personId', $route->parameterNames(), true))) {
                continue;
            }
            $checked++;
            $named = $declared->namesPathPerson ? $declared->pathPersonClasses : [];
            $asked = [...$declared->permissions(), ...array_map(static fn (VisibilityClass $class): Permission => $class->seenWith(), $named)];
            foreach (self::classesAsked((string) file_get_contents((string) (new \ReflectionClass($controller))->getFileName())) as $class) {
                if (! in_array($class->seenWith(), $asked, true)) {
                    $wrong[] = $declared->operationId.' asks '.$class->value.' of its path\'s person and its route declares '.json_encode(array_map(static fn (VisibilityClass $one): string => $one->value, $named));
                }
            }
        }

        $this->assertGreaterThan(100, $checked, 'The routes about a person were found.');
        $this->assertSame([], $wrong);
    }

    public function test_a_controller_that_asks_a_class_is_found_to_ask_it(): void
    {
        $this->assertSame([VisibilityClass::Money], self::classesAsked('return RecordPermissions::notPermitted($request, VisibilityClass::Money);'));
        $this->assertSame(PayerSight::NEEDED, self::classesAsked('private PayerSight $sight,'));
        $this->assertSame([], self::classesAsked('$this->readings->record($caller, $personId, [VisibilityClass::Profile]);'));
    }

    /**
     * The classes of a person a controller's source asks: each it refuses naming, and those the ledger's sight of
     * a payer needs where it asks that sight.
     *
     * @param  string  $source  The controller's source.
     * @return list<VisibilityClass>
     */
    private static function classesAsked(string $source): array
    {
        $asked = [];
        if (str_contains($source, 'PayerSight')) {
            $asked = PayerSight::NEEDED;
        }
        preg_match_all('/notPermitted\(\$\w+, VisibilityClass::(\w+)\)/', $source, $refused);
        foreach ($refused[1] as $case) {
            $class = constant(VisibilityClass::class.'::'.$case);
            if ($class instanceof VisibilityClass && ! in_array($class, $asked, true)) {
                $asked[] = $class;
            }
        }

        return $asked;
    }
}
