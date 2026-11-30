<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Controllers\Api\BillingSwitch\SwitchMembershipBiller;
use App\Http\Controllers\Api\Charges\ListPersonPaymentMethods;
use App\Http\Controllers\Api\People\ChangePerson;
use App\Http\Controllers\Api\People\ChangePersonDateOfBirth;
use App\Http\Controllers\Api\People\ListPersonRequirements;
use App\Http\Controllers\Api\People\ReadPerson;
use App\Http\Controllers\Api\People\ReadPersonPhoto;
use App\Http\Controllers\Api\People\ReadPersonPrivatePhoto;
use App\Http\Controllers\Api\People\SetPersonCourseFields;
use App\Http\Controllers\Api\People\SetPersonProfileFields;
use App\Http\Controllers\Api\RecurringItems\RenewRecurringItem;
use App\Services\Ledger\PayerSight;
use App\Services\Permissions\PersonReads;
use App\Support\Api\OperationDeclarations;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Permissions\PathPersonClassesAskedTest;
use Tests\TestCase;

/**
 * An operation about the person its path names declares every class of that person its own code asks
 * (docs/design.md SEC-10, R129): the step that resolves the path judges an id of none by what the route declares,
 * asking the caller for every record the operation's keys and the key that shows each class declared, so a class
 * the code asks whose key is none of those is asked of a person who exists and not of an id of none, and the two
 * are told apart by a caller who does not hold it. The code asks a class where its controller refuses naming it,
 * or asks the ledger's sight of a payer, which needs the payer's money and name.
 *
 * It reads the controller's own text, so it cannot see a class asked in any other way: through a service other than
 * the ledger's sight of a payer, or in the controller by the person's visible classes (`visibleClasses()`) or a
 * refusal whose class is a variable. The second of these is seen: each controller of an operation about a person
 * that asks either is named below with what it does with the answer, so a new one fails until it is read and
 * named. A class asked through a service is held by {@see PathPersonClassesAskedTest}, which asks the server as a
 * caller who holds what the route declares, and compares the refusal for a real person with the one for none.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class PathPersonClassesDeclaredTest extends TestCase
{
    /**
     * The controllers of an operation about a person that ask the person's classes in a way this test does not
     * read, by class name, each with what it does with the answer: none refuses the caller for a class apart from
     * what the route declares.
     *
     * @var array<string, string>
     */
    private const array READ_OTHERWISE = [
        SwitchMembershipBiller::class => 'refuses naming the first of the payer\'s name and money, then the holder\'s name, it does not see: classes its route declares',
        ListPersonPaymentMethods::class => 'refuses naming money, which its route declares and its text names',
        ListPersonRequirements::class => 'refuses an instructor who reached their student naming the key the read asked of them, a permission its route declares, never a class',
        ReadPerson::class => 'records which classes the read gave; refuses nothing by them',
        ChangePerson::class => 'refuses a stated age sent by a caller not shown the age as malformed input, past the records',
        ChangePersonDateOfBirth::class => 'refuses a date of birth sent by a caller not shown the age as malformed input, past the records',
        SetPersonCourseFields::class => 'hands the classes to the setter, which takes only the fields shown; refuses nothing by them',
        SetPersonProfileFields::class => 'hands the classes to the setter, which takes only the fields shown; refuses nothing by them',
        ReadPersonPhoto::class => 'chooses by the profile whether the photo is given the way an instructor is given it; the file is refused by the answer writer',
        ReadPersonPrivatePhoto::class => 'chooses by the private photo whether it is given the way an instructor is given it; the file is refused by the answer writer',
        RenewRecurringItem::class => 'shows the payer on the answer only where the caller sees the payer\'s name; refuses nothing by it',
    ];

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
            // A path that names a person asks the one person check of them, readPerson's keys (PersonReads).
            $asked = [...$declared->permissions(), ...($declared->namesPathPerson ? PersonReads::KEYS : []), ...array_map(static fn (VisibilityClass $class): Permission => $class->seenWith(), $named)];
            $source = (string) file_get_contents((string) (new \ReflectionClass($controller))->getFileName());
            if ((preg_match('/visibleClasses\(|notPermitted\(\$\w+, \$/', $source) === 1) !== isset(self::READ_OTHERWISE[$controller])) {
                $wrong[] = $declared->operationId.' asks its path\'s person\'s classes in a way this test does not read, and is '.(isset(self::READ_OTHERWISE[$controller]) ? 'named but no longer does' : 'not named').': '.$controller;
            }
            foreach (self::classesAsked($source) as $class) {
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
