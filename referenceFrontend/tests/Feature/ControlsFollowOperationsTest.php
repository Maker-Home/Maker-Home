<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiClient;
use App\ApiClient\BuiltInHolder;
use App\ApiClient\Relationship;
use App\Http\Controllers\Admin\Announcements\PostAnnouncement;
use App\Http\Controllers\Admin\Certifications\CreateCertificationDocument;
use App\Http\Controllers\Admin\Certifications\GrantCertification;
use App\Http\Controllers\Admin\Closures\DeclareClosure;
use App\Http\Controllers\Admin\Closures\LiftClosure;
use App\Http\Controllers\Admin\Documents\CreateDocument;
use App\Http\Controllers\Admin\Imports\LinkImportedRecord;
use App\Http\Controllers\Admin\Memberships\ChangeMembershipPlan;
use App\Http\Controllers\Admin\People\AddGuardian;
use App\Http\Controllers\Admin\People\AttachScan;
use App\Http\Controllers\Admin\Roles\GrantRole;
use App\Http\Controllers\Admin\Sessions\AddRegistration;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\Home\HomeShortcuts;
use App\Support\Api\OperationPermission;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * A control is enabled exactly where its call of the API is allowed: it names the operation it calls,
 * and the generated client says which permission that operation asks ({@see OperationPermission}). The
 * check walks every template and every class of the frontend.
 *
 * - No class or template asks whether a permission key is held: it asks `mayCall()` of an operation.
 *   A permission key is named only by the screens that show and set permissions, as data.
 * - Every `mayCall()` names an operation the client has.
 * - Every `<x-permitted-action>` of an admin screen names its `operation`, or is enabled by the server's
 *   own answer of what the person may do with the record (`yours`), and its `when` holds no permission of
 *   its own. A portal page asks nothing of keys and draws what the server answers, and a kit part is given
 *   its `when` by the page that draws it.
 * - The operation a `<x-permitted-action>` names is one its control calls: the controller of a route its
 *   slot names, or of the form it stands in, calls it, itself or through a class it is given, or, where
 *   the route is a page, a form of that page sends to a route whose controller does. Its `also` names
 *   only calls the control makes too. A link is not followed a page further.
 * - Every entry of the admin menu names a read its page makes.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class ControlsFollowOperationsTest extends TestCase
{
    /** The folders whose code names permission keys as data: the screens that show and set permissions. */
    private const array KEYS_AS_DATA = [
        'app/Support/Admin/Permissions/',
        'app/Support/Admin/Roles/',
        'app/Services/Admin/PermissionCatalogue.php',
        'app/Services/Admin/CurrentPerson.php',
        'app/Support/Kit/PermissionSamples.php',
        'app/Http/Controllers/Admin/Roles/ListRoleGrants.php',
        'app/Services/Admin/GlobalAdminHolders.php',
        'app/Http/Controllers/Admin/Keys/ShowNewIntegrationKey.php',
        'app/Http/Controllers/Admin/Hardware/HardwareActivity.php',
    ];

    /**
     * The permissions an operation's own code asks a second time (its `x-alsoAsks`) and no operation asks
     * as its own, which the client therefore states for no operation: a page that draws what they give
     * names them, as data, by their case.
     */
    private const array ALSO_ASKED = ['EventsDemandView', 'MessagesBroadcastView', 'MessagesDocumentView'];

    /**
     * The controls the walk finds no route of, by template and test id, each with the reason: each is drawn
     * disabled alone, or sends to a route the page is given as data. Each entry must be reached.
     */
    private const array UNROUTED = [
        'admin/sessions/attendance.blade.php#submitBox' => 'The confirm sends to the route the page gives as $submit[\'action\'], SubmitAttendance; the control reads the server\'s maySubmitAttendance.',
        'admin/money/paymentSettings/index.blade.php#priority' => 'A field of the form of the payment settings, which sends to the setting\'s save, setSetting.',
        'admin/sessions/classTime.blade.php#editClassTime' => 'The link is the row\'s own address, the form of a correction of the time entry.',
        'admin/people/assignAccessCard.blade.php#assignAccessCardForm' => 'The form sends to the address its template works out as $action, AssignAccessCard, which calls assignAccessCard.',
        'admin/people/attachScan.blade.php#attachScanForm' => 'The form sends to the address the page is given as $action, AttachScan, which calls setSignatureScan.',
        'admin/hardware/show.blade.php#replaceHardwareKey' => 'Drawn disabled alone where the person may not see the piece\'s key; otherwise followed through admin.hardware.replaceKey.',
        'admin/hardware/show.blade.php#revokeHardwareKey' => 'As replaceHardwareKey, through admin.hardware.revokeKey.',
        'hardware/tablet/card.blade.php#pointTablet' => 'Drawn disabled alone: a tablet is pointed from its own screen.',
        'admin/sessions/instructors.blade.php#removeInstructor' => 'The confirm sends, by its form attribute, the form drawn after the session\'s form (admin/sessions/instructorForms.blade.php) to admin.sessions.instructors.remove, RemoveSessionInstructor, which calls setSessionInstructors.',
    ];

    /**
     * The controls whose call is made a step or more after the page their route opens (a review, a
     * search, a confirm), by template and test id, each with the controller that makes the call: the walk
     * checks that it does.
     */
    private const array STEPS = [
        'admin/announcements/index.blade.php#newAnnouncement' => PostAnnouncement::class,
        'admin/certifications/show.blade.php#newCertificationDocument' => CreateCertificationDocument::class,
        'admin/certifications/show.blade.php#grantCertification' => GrantCertification::class,
        'admin/closures/index.blade.php#declareClosure' => DeclareClosure::class,
        'admin/closures/period.blade.php#periodContinue' => DeclareClosure::class,
        'admin/closures/sessions.blade.php#eventsContinue' => DeclareClosure::class,
        'admin/closures/show.blade.php#liftClosure' => LiftClosure::class,
        'admin/documents/index.blade.php#createPage' => CreateDocument::class,
        'admin/documents/index.blade.php#createFirstPage' => CreateDocument::class,
        'admin/sessions/registrations.blade.php#addRegistrant' => AddRegistration::class,
        'admin/imports/unplacedActions.blade.php#findPersonToLink' => LinkImportedRecord::class,
        'admin/memberships/show.blade.php#changePlanLink' => ChangeMembershipPlan::class,
        'admin/people/agreementsCard.blade.php#attachScan' => AttachScan::class,
        'admin/people/guardiansCard.blade.php#addGuardian' => AddGuardian::class,
        'admin/roles/index.blade.php#giveARole' => GrantRole::class,
    ];

    /**
     * The controls that name their operation in the data they are drawn from, not in the template, by
     * template and test id, each with the test that holds it.
     */
    private const array NAMED_ELSEWHERE = [
        'admin/certifications/requiresCard.blade.php#addRequirement' => 'The place\'s type picks setAreaRequirements or setToolRequirements, the call of AddRequirement.',
        'admin/certifications/requiresCard.blade.php#removeRequirement' => 'As addRequirement, the call of RemoveRequirement.',
        'admin/certifications/requirementForm.blade.php#addRequirementForm' => 'The form\'s Save names PlaceRequirements::operation() of the place\'s type, setAreaRequirements or setToolRequirements, the call of AddRequirement.',
        'admin/places/mark.blade.php#outOfServiceForm' => 'The form\'s Save names Places::operation() of the place\'s type, takeAreaOutOfService or takeToolOutOfService, the call of MarkPlace.',
        'admin/home/index.blade.php#\'shortcut-\'.$shortcut[\'routeName\']' => 'test_every_shortcut_of_the_home_names_the_operation_its_page_reads_by',
        'admin/people/activityCard.blade.php#activityLink' => 'ActivityWords::link() names the read of the page each line leads to; test_a_lines_link_is_drawn_disabled_where_the_caller_may_not_open_its_record',
    ];

    /**
     * The controls whose `when`, worked out by the controller that draws the page, asks operations beside
     * the control's own, by template and test id, each with those operations: the act is refused until
     * something else is done first, which these make.
     */
    private const array WHEN_ASKS = [
        // An area that holds tools or hardware is deleted only by one who may move them out of it first.
        'admin/places/show.blade.php#retirePlace' => ['changeTool', 'setHardwareLocation'],
    ];

    /**
     * The `when` of a control that names no operation: it reads the server's own answer of what the person
     * may do with the record, `yours` or a field `may…` of the record, which answers for whoever the
     * operation has built in (the record's own person, the class's instructor) as for a role.
     */
    private const string SERVERS_OWN_ANSWER = '/->yours\??->|^\$\w+->may[A-Z]\w*(?: === true)?$/';

    /** @var array<string, list<string>> The operations each class calls, once read, by the class's name. */
    private array $calls = [];

    public function test_no_class_or_template_asks_whether_a_permission_key_is_held(): void
    {
        $found = [];
        foreach ($this->files(['app', 'resources/views']) as $path => $text) {
            if (str_starts_with($path, 'app/ApiClient/')) {
                continue;
            }
            if (preg_match('/->holds\(|\$holds\(/', $text) === 1) {
                $found[] = $path.': asks holds()';
            }
            $asData = array_any(self::KEYS_AS_DATA, static fn (string $prefix): bool => str_starts_with($path, $prefix));
            preg_match_all('/PermissionKey::([A-Z]\w*)/', $text, $named);
            if (! $asData && array_diff($named[1], self::ALSO_ASKED) !== []) {
                $found[] = $path.': names a permission key';
            }
        }

        $this->assertSame([], $found, 'Ask mayCall() of the operation the control or the read calls.');
    }

    public function test_every_call_asked_about_is_an_operation_of_the_client(): void
    {
        $found = [];
        foreach ($this->files(['app', 'resources/views']) as $path => $text) {
            if (str_starts_with($path, 'app/ApiClient/')) {
                continue;
            }
            foreach (self::operationsNamed($text) as [$operation]) {
                if (! OperationPermission::exists($operation)) {
                    $found[] = $path.': '.$operation;
                }
            }
        }

        $this->assertSame([], $found, 'Each of these names an operation the API does not have, so its control is drawn disabled.');
    }

    public function test_no_control_is_keyed_by_an_operation_only_a_relationship_may_call_unless_it_names_the_relationship(): void
    {
        $found = [];
        foreach ($this->files(['app', 'resources/views']) as $path => $text) {
            if (str_starts_with($path, 'app/ApiClient/')) {
                continue;
            }
            foreach (self::operationsNamed($text) as [$operation, $namesRelationship]) {
                if (! $namesRelationship && OperationPermission::exists($operation) && self::onlyARelationshipMayCall($operation)) {
                    $found[] = $path.': '.$operation;
                }
            }
        }

        $this->assertSame([], $found, 'Only a relationship to the record may make these calls: name it (`mayCallOnOwn`, `mayCallAs`, `:relationships`) or draw the server\'s own answer of the record (`yours`).');
    }

    public function test_each_relationship_a_control_names_is_one_its_operation_is_built_in_for(): void
    {
        $found = [];
        foreach ($this->files(['resources/views']) as $path => $text) {
            $text = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $text);
            foreach (self::permittedActions($text) as [$attributes]) {
                if (preg_match('/:relationships="([^"]*)"/', $attributes, $claimed) !== 1 || preg_match('/(?<!:)\boperation="([\w|]+)"/', $attributes, $listed) !== 1) {
                    continue;
                }
                $place = substr($path, strlen('resources/views/')).'#'.(preg_match('/testid="([^"]+)"/', $attributes, $id) === 1 ? $id[1] : '?');
                // The control works where any one of its operations may be called, so what it names is
                // checked against what any of them is built in for.
                $operations = array_values(array_filter(explode('|', $listed[1]), OperationPermission::exists(...)));
                $builtIn = [];
                foreach ($operations as $operation) {
                    foreach ([...OperationPermission::builtInFor($operation), ...OperationPermission::builtInForEach($operation)] as $holder) {
                        if ($holder instanceof Relationship) {
                            $builtIn[] = $holder;
                        }
                    }
                }
                if ($operations === []) {
                    continue;
                }
                if ($builtIn === []) {
                    $found[] = $place.': '.$listed[1].' is built in for no relationship';

                    continue;
                }
                preg_match_all('/Relationship::(\w+)/', $claimed[1], $cases);
                foreach (array_unique($cases[1]) as $case) {
                    $relationship = constant(Relationship::class.'::'.$case);
                    if (! in_array($relationship, $builtIn, true)) {
                        $found[] = $place.': '.$listed[1].' is not built in for '.$relationship->value;
                    }
                }
            }
        }

        $this->assertSame([], $found, 'A control names only the relationships its operation is built in for, as the contract declares them: a relationship it is not built in for never enables it.');
    }

    public function test_every_permitted_action_names_the_operation_its_control_calls(): void
    {
        $found = [];
        $reached = [];
        foreach ($this->files(['resources/views/admin', 'resources/views/hardware']) as $path => $text) {
            $text = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $text);
            foreach (self::permittedActions($text) as [$attributes, $slot, $at]) {
                $place = substr($path, strlen('resources/views/')).'#'.(preg_match('/testid="([^"]+)"/', $attributes, $id) === 1 ? $id[1] : '?');
                $when = preg_match('/:when="([^"]*)"/', $attributes, $whenMatch) === 1 ? $whenMatch[1] : '';
                if (preg_match('/(?<!:)\boperation="([\w|]+)"/', $attributes, $operation) !== 1) {
                    $reached[] = $place;
                    if (preg_match(self::SERVERS_OWN_ANSWER, $when) === 1 || array_key_exists($place, self::NAMED_ELSEWHERE)) {
                        continue;
                    }
                    $found[] = $place.': names no operation';

                    continue;
                }
                if (preg_match('/\$may|[\'"]may[A-Z]|permitted|mayCall/', $when) === 1) {
                    $found[] = $place.': its when asks a permission ('.$when.')';
                }
                $routes = self::routesOf($slot, $text, $at);
                if ($routes === []) {
                    if (! array_key_exists($place, self::UNROUTED)) {
                        $found[] = $place.': names no route, so '.$operation[1].' cannot be followed';
                    }
                    $reached[] = $place;

                    continue;
                }
                $calls = [];
                foreach ($routes as $route) {
                    $calls = [...$calls, ...$this->routeCalls($route)];
                }
                foreach ((array) (self::STEPS[$place] ?? []) as $step) {
                    $calls = [...$calls, ...$this->classCalls($step, 2)];
                    $reached[] = $place;
                }
                if (array_intersect(explode('|', $operation[1]), $calls) === []) {
                    $found[] = $place.': names '.$operation[1].', and its control calls '.(array_unique($calls) === [] ? 'nothing found' : implode(', ', array_unique($calls)));
                }
                $also = preg_match('/(?<!:)\balso="([\w,]+)"/', $attributes, $alsoMatch) === 1 ? explode(',', $alsoMatch[1]) : [];
                foreach (array_diff($also, $calls) as $missing) {
                    $found[] = $place.': also names '.$missing.', which its control does not call';
                }
            }
        }

        $this->assertSame([], $found, 'Each of these controls is enabled by an operation other than the one it calls.');
        $this->assertSame([], array_values(array_diff([...array_keys(self::UNROUTED), ...array_keys(self::STEPS)], $reached)), 'Each of these is listed for a control the walk does not find.');
    }

    public function test_a_when_a_page_works_out_asks_only_the_operations_its_control_names(): void
    {
        $classes = $this->files(['app/Http/Controllers', 'app/Services']);
        $found = [];
        $reached = [];
        foreach ($this->files(['resources/views/admin', 'resources/views/hardware']) as $path => $text) {
            $template = str_replace('/', '.', substr($path, strlen('resources/views/'), -strlen('.blade.php')));
            $drawers = array_filter($classes, static fn (string $class): bool => str_contains($class, "'".$template."'"));
            foreach (self::permittedActions((string) preg_replace('/\{\{--.*?--\}\}/s', '', $text)) as [$attributes]) {
                if (preg_match('/(?<!:)\boperation="([\w|]+)"/', $attributes, $operation) !== 1 || preg_match('/:when="([^"]*)"/', $attributes, $when) !== 1) {
                    continue;
                }
                $place = substr($path, strlen('resources/views/')).'#'.(preg_match('/testid="([^"]+)"/', $attributes, $id) === 1 ? $id[1] : '?');
                $named = [...explode('|', $operation[1]), ...(preg_match('/(?<!:)\balso="([\w,]+)"/', $attributes, $also) === 1 ? explode(',', $also[1]) : []), ...(self::WHEN_ASKS[$place] ?? [])];
                preg_match_all('/\$(\w+)\b(?!\s*\??->|\s*\[)/', $when[1], $variables);
                foreach ($variables[1] as $variable) {
                    foreach ($drawers as $class) {
                        preg_match_all('/^\s*\''.$variable.'\' => (.*)$/m', $class, $lines);
                        foreach ($lines[1] as $expression) {
                            preg_match_all('/\'(\w+)\'/', self::withMethodsItCalls($expression, $class), $literals);
                            foreach (array_unique($literals[1]) as $asked) {
                                if (OperationPermission::exists($asked) && in_array($asked, self::WHEN_ASKS[$place] ?? [], true)) {
                                    $reached[] = $place;
                                }
                                if (OperationPermission::exists($asked) && ! in_array($asked, $named, true)) {
                                    $found[] = $place.': its when $'.$variable.' asks '.$asked.', and the control names '.implode(', ', $named);
                                }
                            }
                        }
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($found)), 'A when a controller works out asks only what its control calls: name the operation on the control, or ask it in the when.');
        $this->assertSame([], array_values(array_diff(array_keys(self::WHEN_ASKS), $reached)), 'Each of these is listed for a when the walk does not find asking it.');
    }

    public function test_every_entry_of_the_menu_names_a_read_its_page_makes(): void
    {
        $found = [];
        foreach ($this->app->make(AdminMenu::class)->entries() as $entry) {
            $controller = explode('@', $this->app->make(Router::class)->getRoutes()->getByName($entry->routeName)?->getActionName() ?? '')[0];
            $calls = [...$this->routeCalls($entry->routeName), ...(class_exists($controller) ? $this->classGates($controller, 1) : [])];
            foreach ($entry->operations as $operation) {
                if (is_string($operation) && ! in_array($operation, $calls, true)) {
                    $found[] = $entry->label.': '.$operation;
                }
            }
        }

        $this->assertSame([], $found, 'Each of these entries is enabled by an operation its page does not call.');
    }

    public function test_every_shortcut_of_the_home_names_the_operation_its_page_reads_by(): void
    {
        $found = [];
        foreach ($this->app->make(HomeShortcuts::class)->all() as $shortcut) {
            if (! in_array($shortcut->operation, $this->routeCalls($shortcut->routeName), true)) {
                $found[] = $shortcut->label.': '.$shortcut->operation;
            }
        }

        $this->assertSame([], $found, 'Each of these shortcuts is enabled by an operation its page does not call.');
    }

    /**
     * The routes a control leads to: those its slot names, or where it names none, those of a template its
     * slot includes and of the form it stands in.
     *
     * @param  string  $slot  The control's slot.
     * @param  string  $text  The whole template.
     * @param  int  $at  Where the control starts in the template.
     * @return list<string>
     */
    private static function routesOf(string $slot, string $text, int $at): array
    {
        preg_match_all('/route\(\'([\w.]+)\'/', $slot, $named);
        $routes = $named[1];
        preg_match_all('/@include(?:When|If)?\((?:[^,()]*,\s*)?\'([\w.]+)\'/', $slot, $included);
        foreach ($included[1] as $part) {
            $file = resource_path('views/'.str_replace('.', '/', $part).'.blade.php');
            if (is_file($file) && preg_match_all('/route\(\'([\w.]+)\'/', (string) file_get_contents($file), $inside) > 0) {
                $routes = [...$routes, ...$inside[1]];
            }
        }
        if ($routes === []) {
            $before = substr($text, 0, $at);
            $open = strrpos($before, '<form');
            $close = strrpos($before, '</form>');
            if ($open !== false && ($close === false || $close < $open) && preg_match('/route\(\'([\w.]+)\'/', substr($before, $open), $form) === 1) {
                $routes[] = $form[1];
            }
        }

        return $routes;
    }

    public function test_the_walk_finds_a_control_keyed_by_another_operation(): void
    {
        $this->assertContains('suspendPerson', $this->routeCalls('admin.people.suspend'));
        $this->assertNotContains('reinstatePerson', $this->routeCalls('admin.people.suspend'));
        $this->assertSame([['operation="suspendPerson" label="Suspend" testid="suspend"', 'x', 0]], self::permittedActions('<x-permitted-action operation="suspendPerson" label="Suspend" testid="suspend">x</x-permitted-action>'));
        $this->assertSame([[':href="route(\'admin.people.suspend\')" operation="suspendPerson"', ' :href="route(\'admin.people.suspend\')" operation="suspendPerson"Suspend', 0]], self::permittedActions('<x-button :href="route(\'admin.people.suspend\')" operation="suspendPerson">Suspend</x-button><x-button href="/back">Back</x-button>'));
        $this->assertSame(['admin.people.suspend'], self::routesOf('<button>Suspend</button>', '<form method="post" action="{{ route(\'admin.people.suspend\') }}"><x-permitted-action>', 70));
    }

    /**
     * An expression a controller gives a page, with the bodies of the methods of its own class it calls,
     * one step on, so what those ask is read with it.
     *
     * @param  string  $expression  The expression, as written on its line.
     * @param  string  $class  The class it is written in.
     */
    private static function withMethodsItCalls(string $expression, string $class): string
    {
        preg_match_all('/\$this->(\w+)\(/', $expression, $calls);
        foreach ($calls[1] as $method) {
            if (preg_match('/function '.$method.'\(.*?\n    \}\n/s', $class, $body) === 1) {
                $expression .= "\n".$body[0];
            }
        }

        return $expression;
    }

    /**
     * The operations a class or a template names to ask whether the person may call them: in a `mayCall`,
     * `mayCallOnOwn`, `mayCallAs` or `allows` by a literal id, or in an `operation` or `also` attribute,
     * each with whether the ask names what the person is to the record.
     *
     * @param  string  $text  The class or the template.
     * @return list<array{0: string, 1: bool}>
     */
    private static function operationsNamed(string $text): array
    {
        $named = [];
        preg_match_all('/\b(mayCall|mayCallOnOwn|mayCallAs|allows)\(\'(\w+)\'/', $text, $asked, PREG_SET_ORDER);
        foreach ($asked as $ask) {
            $named[] = [$ask[2], $ask[1] === 'mayCallOnOwn' || $ask[1] === 'mayCallAs'];
        }
        foreach (self::permittedActions($text) as [$attributes]) {
            $relationship = preg_match('/:relationships="/', $attributes) === 1;
            preg_match_all('/(?<!:)\b(?:operation|also)="([\w|,]+)"/', $attributes, $listed);
            foreach ($listed[1] as $list) {
                foreach (preg_split('/[|,]/', $list) ?: [] as $operation) {
                    $named[] = [$operation, $relationship];
                }
            }
        }

        return $named;
    }

    /**
     * Whether only a relationship to one record may make a call: it asks no key a role is given, is not
     * public, and is built in for nobody the person's own read answers (anyone signed in, a member in good
     * standing), so a question that names no relationship always answers no.
     *
     * @param  string  $operation  The operation's id.
     */
    private static function onlyARelationshipMayCall(string $operation): bool
    {
        return OperationPermission::of($operation) === OperationPermission::NONE
            && ! OperationPermission::isPublic($operation)
            && array_all(OperationPermission::builtInFor($operation), static fn (Relationship|BuiltInHolder $holder): bool => $holder instanceof Relationship);
    }

    /**
     * The `<x-permitted-action>` parts of a template, each as its attributes and its slot, and the
     * `<x-button>` parts that are drawn disabled as it draws them (an `operation`, `also`, `relationships`
     * or `when` of their own), each as its attributes and, as the slot, its attributes with its words, since
     * its address is an attribute, and the `<x-modal-page>` forms whose Save is so drawn, each as its
     * attributes and, as the slot, the address it sends to; all in the order they stand.
     *
     * @param  string  $text  The template.
     * @return list<array{0: string, 1: string, 2: int}> Each with where it starts.
     */
    private static function permittedActions(string $text): array
    {
        preg_match_all('/<x-permitted-action\b((?:[^>"]|"[^"]*")*?)(?:\/>|>(.*?)<\/x-permitted-action>)/s', $text, $parts, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $found = array_map(static fn (array $part): array => [trim($part[1][0]), ($part[2][0] ?? ''), $part[0][1]], $parts);
        preg_match_all('/<x-button\b((?:[^>"]|"[^"]*")*?)(?:\/>|>(.*?)<\/x-button>)/s', $text, $buttons, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($buttons as $button) {
            if (preg_match('/(?<![\w-])(?::?operation|:?also|:?relationships|:when)=/', $button[1][0]) === 1) {
                $found[] = [trim($button[1][0]), $button[1][0].($button[2][0] ?? ''), $button[0][1]];
            }
        }
        preg_match_all('/<x-modal-page\b((?:[^>"]|"[^"]*")*?)>/s', $text, $forms, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($forms as $form) {
            if (preg_match('/(?<![\w-])(?::?operation|:?also|:?relationships|:when)=/', $form[1][0]) === 1) {
                $found[] = [trim($form[1][0]), preg_match('/:action="([^"]*)"/', $form[1][0], $action) === 1 ? $action[1] : '', $form[0][1]];
            }
        }
        usort($found, static fn (array $one, array $other): int => $one[2] <=> $other[2]);

        return $found;
    }

    /**
     * The operations a route of the frontend leads to: those its controller calls, and for a page, those
     * of the routes the page's forms send to and, a step further, of the pages it links to.
     *
     * @param  string  $name  The route's name.
     * @param  int  $depth  How many pages on to follow its links.
     * @return list<string>
     */
    private function routeCalls(string $name, int $depth = 0): array
    {
        $route = $this->app->make(Router::class)->getRoutes()->getByName($name);
        if ($route === null) {
            return [];
        }
        $controller = explode('@', $route->getActionName())[0];
        if (! class_exists($controller)) {
            return [];
        }
        $calls = $this->classCalls($controller, 2);
        if (in_array('GET', $route->methods(), true)) {
            $source = (string) file_get_contents((string) new ReflectionClass($controller)->getFileName());
            preg_match_all('/(?:make|view|page)\(\s*\'([\w.]+)\'/', $source, $views);
            foreach ($views[1] as $view) {
                foreach ($this->sentRoutes($view, [], $depth > 0) as $sent) {
                    $calls = [...$calls, ...$this->routeCalls($sent, $depth - 1)];
                }
            }
        }

        return array_values(array_unique($calls));
    }

    /**
     * The routes other than GET that a template and the templates it includes name, and its GET routes too
     * where links are followed.
     *
     * @param  string  $view  The template's name.
     * @param  list<string>  $seen  The templates already read on this walk.
     * @param  bool  $links  Whether its GET routes are named too.
     * @return list<string>
     */
    private function sentRoutes(string $view, array $seen, bool $links): array
    {
        $file = resource_path('views/'.str_replace('.', '/', $view).'.blade.php');
        if (in_array($view, $seen, true) || ! is_file($file)) {
            return [];
        }
        $text = (string) file_get_contents($file);
        $routes = $this->app->make(Router::class)->getRoutes();
        preg_match_all('/route\(\'([\w.]+)\'/', $text, $named);
        $sent = array_values(array_filter($named[1], static fn (string $name): bool => $links || ! in_array('GET', $routes->getByName($name)?->methods() ?? ['GET'], true)));
        preg_match_all('/@include(?:When|If)?\((?:[^,()]*,\s*)?\'([\w.]+)\'/', $text, $included);
        foreach ($included[1] as $part) {
            $sent = [...$sent, ...$this->sentRoutes($part, [...$seen, $view], $links)];
        }

        return $sent;
    }

    /**
     * The operations a class of the frontend calls, itself or through the classes of the frontend it is
     * given in its constructor, to a depth.
     *
     * @param  class-string  $class  The class.
     * @param  int  $depth  How many steps through the classes it is given to follow.
     * @return list<string>
     */
    private function classCalls(string $class, int $depth): array
    {
        $key = $class.'#'.$depth;
        if (isset($this->calls[$key])) {
            return $this->calls[$key];
        }
        $this->calls[$key] = [];
        $reflection = new ReflectionClass($class);
        $source = (string) file_get_contents((string) $reflection->getFileName());
        preg_match_all('/->(\w+)\(/', $source, $named);
        $calls = array_values(array_filter(array_unique($named[1]), static fn (string $method): bool => $method !== '__construct' && method_exists(ApiClient::class, $method)));
        $constructor = $reflection->getConstructor();
        if ($depth > 0 && $constructor instanceof ReflectionMethod) {
            foreach ($constructor->getParameters() as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof ReflectionNamedType && str_starts_with($type->getName(), 'App\\') && ! str_starts_with($type->getName(), 'App\\ApiClient\\') && class_exists($type->getName())) {
                    $calls = [...$calls, ...$this->classCalls($type->getName(), $depth - 1)];
                }
            }
        }

        return $this->calls[$key] = array_values(array_unique($calls));
    }

    /**
     * The operations a class of the frontend opens its page by, itself or through the classes it is given:
     * those it asks `mayCall()` or the page's gate of ({@see AdminResponses::unlessRoleGrants()}).
     *
     * @param  class-string  $class  The class.
     * @param  int  $depth  How many steps through the classes it is given to follow.
     * @return list<string>
     */
    private function classGates(string $class, int $depth): array
    {
        $reflection = new ReflectionClass($class);
        preg_match_all('/(?:mayCall|unlessRoleGrants|unlessRoleRefusal)\(\'(\w+)\'/', (string) file_get_contents((string) $reflection->getFileName()), $named);
        $gates = $named[1];
        $constructor = $reflection->getConstructor();
        if ($depth > 0 && $constructor instanceof ReflectionMethod) {
            foreach ($constructor->getParameters() as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof ReflectionNamedType && str_starts_with($type->getName(), 'App\\Http\\') && class_exists($type->getName())) {
                    $gates = [...$gates, ...$this->classGates($type->getName(), $depth - 1)];
                }
            }
        }

        return array_values(array_unique($gates));
    }

    /**
     * The text of every PHP and template file under the folders, by its path from the frontend's root.
     *
     * @param  list<string>  $folders  The folders, from the frontend's root.
     * @return array<string, string>
     */
    private function files(array $folders): array
    {
        $root = dirname(__DIR__, 2).'/';
        $files = [];
        foreach ($folders as $folder) {
            $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.$folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($walk as $file) {
                if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), '.php')) {
                    $files[substr($file->getPathname(), strlen($root))] = (string) file_get_contents($file->getPathname());
                }
            }
        }
        ksort($files);

        return $files;
    }
}
