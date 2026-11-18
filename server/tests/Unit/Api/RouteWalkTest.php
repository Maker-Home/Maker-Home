<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Enums\Recovery\RecoveryCaseInclude;
use App\Http\Middleware\CheckPermission;
use App\Services\Includes\RecordIncludes;
use App\Services\Recovery\RecoveryCaseMessagesInclude;
use App\Services\Recovery\RecoveryCaseNotesInclude;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use Illuminate\Routing\Route;
use Tests\Support\Api\RouteWalk;
use Tests\Support\Includes\SampleInclude;
use Tests\Support\Includes\SampleRecordInclude;
use Tests\TestCase;

/**
 * Every operation of the server declares itself whole, and every route on the server is one this plan
 * accounts for (docs/design.md SEC-1, SEC-7, API-10).
 *
 * The census accounts for: the operations, under `/api/v1`, each of which the walk holds to its
 * declarations; Passport's two addresses, `GET /oauth/authorize` and `POST /oauth/token`; and the
 * sign-in pages under `/signIn`, each named.
 *
 * What each operation declares is held to a table written by hand, one file for each tag under
 * `Declarations/`, so that a declaration made looser or stricter on a route fails here by name until
 * its row is changed on purpose: the permission (or `public`), the rate limit class, the reauthentication,
 * the scopes, whether it acts on the caller's own records alone, whether it answers a person its path
 * names whom the caller may not see as not found, whether it takes an `Idempotency-Key`,
 * and the refusal codes its own code can answer beyond the layer's. An operation added adds its row.
 *
 * A row says six more facts only where they hold, and one that leaves a fact out reads as the default
 * written in {@see self::LEFT_OUT}: the visibility classes of its path's person a caller must see to be
 * answered, for an operation that names that person, sorted (none), so a class dropped from the check
 * fails by the operation's name; the answer status it declares beyond 200 and 204 (none), whether
 * only a first-party frontend may call it and whether it keeps its own transactions (both false), what
 * its limit is also counted by, as `field:address`, `pathRecord:eventId` or `caller` (none), and whether
 * it is refused without an `Idempotency-Key` (false).
 *
 * @phpstan-type Row array{table: string, permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: ?int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: ?string, idempotencyKeyRequired?: bool, includable?: array<string, array<string, mixed>>}
 *
 * A read that takes includes holds each in its row under `includable`, by name, with the facts of the
 * contract's `x-includable` but its type: an include with no row, a row with no include and each fact
 * that differs fail by the read's name and the include's.
 */
final class RouteWalkTest extends TestCase
{
    /** What a row that leaves a fact out says of it. */
    private const array LEFT_OUT = ['pathPersonClasses' => [], 'answerStatus' => null, 'firstParty' => false, 'ownTransactions' => false, 'rateLimitTarget' => null, 'idempotencyKeyRequired' => false];

    /** The sign-in pages, each by its method and path (routes/signIn/pages.php and secondFactor.php). */
    private const array SIGN_IN_PAGES = [
        'GET signIn',
        'POST signIn/password',
        'POST signIn/link',
        'GET signIn/linkSent',
        'GET signIn/reset',
        'POST signIn/reset',
        'GET signIn/links',
        'GET signIn/linkNotWorking',
        'GET signIn/emailedLink',
        'POST signIn/emailedLink',
        'GET signIn/newPassword',
        'POST signIn/newPassword',
        'GET signIn/confirmAddress',
        'POST signIn/confirmAddress',
        'GET signIn/addressConfirmed',
        'GET signIn/confirmMessageAddress',
        'POST signIn/confirmMessageAddress',
        'GET signIn/messageAddressConfirmed',
        'GET signIn/reauthentication/{reauthenticationId}',
        'POST signIn/reauthentication/{reauthenticationId}/password',
        'POST signIn/reauthentication/{reauthenticationId}/link',
        'GET signIn/reauthenticationLink',
        'POST signIn/reauthenticationLink',
        'GET signIn/security',
        'POST signIn/security/password',
        'POST signIn/security/signInAddress',
        'POST signIn/security/link',
        'GET signIn/securityLink',
        'POST signIn/securityLink',
        'GET signIn/undoAddress',
        'POST signIn/undoAddress',
        'GET signIn/addressUndone',
        'GET signIn/signOut',
        'POST signIn/signOut',
        // Every other address under /signIn, by any method, answered not found by the pages' own page.
        'GET signIn/{rest?}',
        // The second factor's pages (routes/signIn/secondFactor.php).
        'GET signIn/secondFactor',
        'POST signIn/secondFactor/code',
        'POST signIn/secondFactor/recoveryCode',
        'POST signIn/secondFactor/passkey',
        'GET signIn/secondFactor/reauthentication/{reauthenticationId}',
        'POST signIn/secondFactor/reauthentication/{reauthenticationId}/code',
        'POST signIn/secondFactor/reauthentication/{reauthenticationId}/recoveryCode',
        'POST signIn/secondFactor/reauthentication/{reauthenticationId}/passkey',
        'GET signIn/secondFactor/change',
        'POST signIn/secondFactor/change/code',
        'POST signIn/secondFactor/change/recoveryCode',
        'POST signIn/secondFactor/change/passkey',
        'GET signIn/secondFactor/link',
        'POST signIn/secondFactor/link/code',
        'POST signIn/secondFactor/link/recoveryCode',
        'POST signIn/secondFactor/link/passkey',
        'GET signIn/secondFactor/again',
        'POST signIn/secondFactor/again/code',
        'POST signIn/secondFactor/again/recoveryCode',
        'POST signIn/secondFactor/again/passkey',
        'POST signIn/secondFactor/again/password',
        'POST signIn/secondFactor/startAgain',
        'GET signIn/security/secondFactor',
        'POST signIn/security/secondFactor/authenticator',
        'GET signIn/security/secondFactor/authenticator',
        'POST signIn/security/secondFactor/authenticator/confirm',
        'POST signIn/security/secondFactor/passkey',
        'GET signIn/security/secondFactor/passkey',
        'POST signIn/security/secondFactor/passkey/register',
        'POST signIn/security/secondFactor/recoveryCodes',
        'GET signIn/security/secondFactor/recoveryCodes',
        'POST signIn/security/secondFactor/authenticators/{authenticatorId}/remove',
        'POST signIn/security/secondFactor/passkeys/{passkeyId}/remove',
    ];

    public function test_every_operation_in_the_route_files_declares_itself_whole(): void
    {
        $walk = new RouteWalk($this->app);

        $this->assertSame([], $walk->findings($walk->load(base_path('routes/api'))));
    }

    public function test_only_the_actions_that_change_how_a_person_signs_in_ask_a_reauthentication_each_time(): void
    {
        $walk = new RouteWalk($this->app);
        $operations = $this->app->make(OperationDeclarations::class);
        $each = [];
        foreach ($walk->load(base_path('routes/api')) as $route) {
            $declared = $operations->read($route);
            if ($declared->reauthentication === Reauthentication::Each) {
                $each[] = $declared->operationId;
            }
        }
        sort($each);

        // The printed code is named until it is withdrawn; every other action asks a standing reauthentication (SEC-59).
        $this->assertSame(['beginAuthenticatorSetUp', 'beginPasskeySetUp', 'changeOwnPassword', 'makePrintedCode', 'makeRecoveryCodes', 'removeAuthenticator', 'removePasskey', 'requestOwnSignInAddressChange'], $each);
    }

    public function test_every_operation_declares_what_its_row_in_the_tables_says(): void
    {
        $walk = new RouteWalk($this->app);

        $this->assertSame([], $this->differences($walk->load(base_path('routes/api')), self::tables()));
    }

    public function test_the_tables_find_an_operation_with_no_row_and_a_row_with_no_operation(): void
    {
        $walk = new RouteWalk($this->app);
        $tables = self::tables();
        unset($tables['giveRole']);
        $tables['readNothing'] = ['table' => 'Roles', 'permission' => 'public', 'rateLimitClass' => 'admin', 'reauthentication' => 'none', 'scopes' => [], 'ownRecords' => false, 'namesPerson' => false, 'idempotencyKey' => false, 'refusals' => []];

        $this->assertSame(
            ['giveRole: has no row in tests/Unit/Api/Declarations/Roles.php', 'readNothing: has a row in tests/Unit/Api/Declarations/Roles.php and no operation'],
            $this->differences($walk->load(base_path('routes/api')), $tables),
        );
    }

    public function test_the_tables_find_each_fact_that_differs_from_its_row(): void
    {
        $walk = new RouteWalk($this->app);
        $routes = $walk->load(base_path('routes/api'));
        $changed = [
            'permission' => ['system.roleView', '"system.globalAdmin"', '"system.roleView"'],
            'rateLimitClass' => ['publicReading', '"admin"', '"publicReading"'],
            'reauthentication' => ['none', '"recent"', '"none"'],
            'scopes' => [['personalToken'], '["everything"]', '["personalToken"]'],
            'ownRecords' => [true, 'false', 'true'],
            'idempotencyKey' => [true, 'false', 'true'],
            'refusals' => [['ownRoles'], '["limitNotAllowed","ownRoles","roleAlreadyHeld","unknownReference"]', '["ownRoles"]'],
            'namesPerson' => [false, 'true', 'false'],
            'pathPersonClasses' => [['name'], '["name","roles"]', '["name"]'],
            'answerStatus' => [null, '201', 'null'],
            'rateLimitTarget' => ['caller', 'null', '"caller"'],
            'idempotencyKeyRequired' => [true, 'false', 'true'],
        ];
        foreach ($changed as $fact => [$value, $declared, $said]) {
            $tables = self::tables();
            /** @var Row $row */
            $row = [...$tables['giveRole'], $fact => $value];
            $tables['giveRole'] = $row;

            $this->assertSame(["giveRole: {$fact} is {$declared}, where its row says {$said}"], $this->differences($routes, $tables), $fact);
        }
    }

    public function test_the_tables_find_an_include_with_no_row_a_row_with_no_include_and_each_fact_that_differs(): void
    {
        $walk = new RouteWalk($this->app);
        $routes = $walk->load(base_path('routes/api'));
        $tables = self::tables();
        $includes = $tables['readPerson']['includable'] ?? [];
        unset($includes['agreements']);
        $includes['messages'] = [...$includes['messages'], 'size' => 20, 'scopes' => ['everything']];
        $includes['photos'] = ['permission' => 'members.person.view', 'reauthentication' => 'none', 'scopes' => ['everything'], 'statements' => 1];
        $tables['readPerson'] = [...$tables['readPerson'], 'includable' => $includes];

        $this->assertSame([
            'readPerson: its include messages has scopes ["everything","personalToken"], where its row says ["everything"]',
            'readPerson: its include messages has size 10, where its row says 20',
            'readPerson: its include agreements has no row',
            "readPerson: its row's include photos is no include",
        ], $this->differences($routes, $tables));
    }

    public function test_the_walk_fails_include_on_a_list_and_a_list_include_continued_by_what_does_not_continue_it(): void
    {
        $walk = new RouteWalk($this->app);
        $includes = new RecordIncludes;
        $give = static fn (object $record, Caller $caller): object => new \stdClass;
        $includes->add(SampleInclude::First, static fn (): RecordInclude => new SampleRecordInclude(SampleInclude::First, Permission::MembersPersonList, $give, continuedBy: 'listPersonMessages'));
        $includes->add(PersonInclude::Messages, static fn (): RecordInclude => new SampleRecordInclude(PersonInclude::Messages, Permission::MessagesRecordView, $give, continuedBy: 'listPersonMemberships'));
        $includes->add(PersonInclude::Agreements, static fn (): RecordInclude => new SampleRecordInclude(PersonInclude::Agreements, Permission::MembersAgreementView, $give, continuedBy: 'readHousehold'));
        $includes->add(RecoveryCaseInclude::Messages, fn (): RecordInclude => $this->app->make(RecoveryCaseMessagesInclude::class));
        $includes->add(RecoveryCaseInclude::Notes, fn (): RecordInclude => $this->app->make(RecoveryCaseNotesInclude::class));
        $this->app->instance(RecordIncludes::class, $includes);

        $findings = $walk->findings($walk->load(base_path('routes/api')));

        $this->assertContains('listPeople: takes include, and only a GET of one record does', $findings);
        $this->assertContains('listPeople: its include first asks another permission, reauthentication or scopes than listPersonMessages, which continues it', $findings);
        $this->assertContains('readPerson: its include messages asks another permission, reauthentication or scopes than listPersonMemberships, which continues it', $findings);
        $this->assertContains('readPerson: its include agreements is continued by readHousehold, which is not a list under its path', $findings);
        $this->assertCount(4, $findings, 'An include continued by its own list, with its permission, reauthentication and scopes, passes.');
    }

    public function test_the_operations_the_application_serves_are_the_ones_the_walk_loads(): void
    {
        $operations = $this->app->make(OperationDeclarations::class);
        $place = static fn (Route $route): string => $route->methods()[0].' '.$route->uri().' '.$route->getControllerClass();
        $served = [];
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if ($operations->isOperation($route)) {
                $served[] = $place($route);
            }
        }
        $walked = array_map($place, (new RouteWalk($this->app))->load(base_path('routes/api')));
        sort($served);
        sort($walked);

        $this->assertNotSame([], $walked);
        $this->assertSame($walked, $served, 'An operation registered anywhere but a route file has no row and is walked by nothing.');
    }

    public function test_the_walk_finds_an_operation_declared_twice_a_missing_declaration_a_misnamed_controller_and_an_unresolved_parameter(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('GET|HEAD api/v1/health: is declared twice', $findings);
        $this->assertContains('GET|HEAD api/v1/health: declares no reauthentication', $findings);
        $this->assertContains('GET|HEAD api/v1/unplanned/{unplannedId}: nothing resolves the path parameter unplannedId', $findings);
        $this->assertContains('GET|HEAD api/v1/health: names the controller Tests\\Support\\Api\\Operations\\ReadSampleStatus, which is not App\\Http\\Controllers\\Api\\<Tag>\\<OperationId>', $findings);
    }

    public function test_the_walk_finds_an_operation_that_takes_a_step_off_its_route(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('GET|HEAD api/v1/unguarded: takes the step '.CheckPermission::class.' off its route, where no operation leaves out a step of the layer', $findings);
    }

    public function test_the_walk_fails_by_name_each_route_that_breaks_a_rule_of_first_party_and_own_transactions(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('GET|HEAD api/v1/frontendFolder: its controller is in the folder FrontendDeclared, whose operations are first-party only, and it does not declare FirstPartyOnly', $findings);
        $this->assertContains('POST api/v1/secretInput: its form request SampleSecretRequest declares the secret input password, which only a first-party operation takes, and it does not declare FirstPartyOnly', $findings);
        $this->assertContains('POST api/v1/ownTransactions: declares KeepsOwnTransactions, which only a first-party operation may, and it does not declare FirstPartyOnly', $findings);
        $this->assertContains('POST api/v1/ownTransactionsWithReauthentication: declares KeepsOwnTransactions beside the reauthentication each, which is claimed in the layer\'s one transaction', $findings);
        $this->assertContains('POST api/v1/ownTransactionsWithKey: declares KeepsOwnTransactions beside KeepIdempotency, whose first answer is kept in the layer\'s one transaction', $findings);
        $this->assertContains('POST api/v1/firstPartyWithKey: declares FirstPartyOnly beside KeepIdempotency, and no first-party operation takes an idempotency key', $findings);
        $this->assertContains('POST api/v1/firstPartyWithValue: gives FirstPartyOnly a value, where it takes none', $findings);
        $this->assertSame([], array_values(array_filter($findings, static fn (string $finding): bool => str_starts_with($finding, 'POST api/v1/ownTransactionsWithReauthentication: its controller'))), 'An operation of a Frontend folder that declares FirstPartyOnly keeps the rule.');
    }

    public function test_the_walk_fails_a_target_on_a_class_that_counts_none_and_a_key_required_where_none_is_kept(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('GET|HEAD api/v1/uncountedTarget: declares a target to count, caller, and its rate limit class publicReading counts none', $findings);
        $this->assertContains('POST api/v1/keyNotKept: declares RequireIdempotencyKey, and does not keep idempotency: it declares KeepIdempotency beside it', $findings);
        $this->assertContains('POST api/v1/nestedTarget: counts its limit by the field price.amount, which is not at the top of its input', $findings);
        $this->assertContains('POST api/v1/keptFile: declares KeepIdempotency, and its answer may be a stored file, whose bytes are streamed and cannot be kept to answer a repeat', $findings);
    }

    public function test_the_walk_fails_an_operation_given_the_person_its_path_names_that_does_not_name_them(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('DELETE api/v1/people/{personId}/sampleNotes: is given the person its path names and does not name them: it declares neither namingPerson nor an answer that is their record, and its permission is not one only the relationship own gives', $findings);
        $letOff = array_keys(RouteWalk::notNamingPerson());
        sort($letOff);
        $this->assertSame(['acceptWaitlistOffer', 'changeSavedView', 'clearRegistrationCompletion', 'clearRegistrationNoShow', 'leaveEventWaitlist', 'markRegistrationNoShow', 'readDirectoryEntry', 'readDirectoryPhoto', 'readEventInstructorPhoto', 'readEventRegistrationPhoto', 'readEventWaitlistEntry', 'readPersonCalendarFeed', 'removeSavedView', 'setRegistrationCompletion'], $letOff, 'Only the directory\'s two reads, a saved view\'s two writes, a place on a waitlist\'s three, a person\'s private calendar feed, the photos of a class\'s roster and of its instructors, and the four marks of a class\'s roster, each proven by its own test, are let off naming their path\'s person.');
    }

    public function test_a_route_file_named_frontend_makes_every_operation_in_it_first_party_only(): void
    {
        $walk = new RouteWalk($this->app);
        $operations = $this->app->make(OperationDeclarations::class);

        $routes = $walk->load(base_path('tests/Support/Api/FirstPartyRoutes'));

        $this->assertCount(2, $routes);
        $this->assertSame([], array_values(array_filter($walk->findings($routes), static fn (string $finding): bool => ! str_contains($finding, 'names the controller'))));
        $this->assertSame([[true, false], [true, true]], array_map(static fn (Route $route): array => [$operations->read($route)->firstParty, $operations->read($route)->keepsOwnTransactions], $routes));
        $this->assertSame([OperationDeclarations::GROUP], OperationDeclarations::routeFileMiddleware(base_path('routes/api/people.php')));
    }

    public function test_a_row_that_differs_from_its_route_in_first_party_or_own_transactions_fails_by_name(): void
    {
        $walk = new RouteWalk($this->app);
        $row = ['table' => 'FrontendDeclared', 'permission' => 'public', 'rateLimitClass' => 'signIn', 'reauthentication' => 'none', 'scopes' => [], 'ownRecords' => false, 'namesPerson' => false, 'idempotencyKey' => false, 'refusals' => []];
        $routes = $walk->load(base_path('tests/Support/Api/FirstPartyRoutes'));

        $leftOut = $this->differences($routes, ['readSampleSignIn' => $row, 'signInWithSample' => [...$row, 'firstParty' => true]]);
        $written = $this->differences($routes, ['readSampleSignIn' => [...$row, 'firstParty' => true, 'ownTransactions' => false], 'signInWithSample' => [...$row, 'firstParty' => true, 'ownTransactions' => true]]);
        $tables = self::tables();
        $tables['giveRole'] = [...$tables['giveRole'], 'firstParty' => true];
        $tables['readCurrentToken'] = [...$tables['readCurrentToken'], 'ownTransactions' => true];
        $loosened = $this->differences($walk->load(base_path('routes/api')), $tables);

        $this->assertSame(['readSampleSignIn: firstParty is true, where its row says false', 'signInWithSample: ownTransactions is true, where its row says false'], $leftOut, 'A row that leaves a fact out reads as false.');
        $this->assertSame([], $written);
        $this->assertSame(['giveRole: firstParty is false, where its row says true', 'readCurrentToken: ownTransactions is false, where its row says true'], $loosened);
    }

    public function test_every_route_on_the_server_is_one_the_plan_accounts_for(): void
    {
        $operations = $this->app->make(OperationDeclarations::class);
        $unaccounted = [];
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            $method = $route->methods()[0];
            $uri = $route->uri();
            $accounted = match (true) {
                $operations->isOperation($route) => str_starts_with($uri, 'api/v1/'),
                $uri === 'oauth/authorize' => $method === 'GET',
                $uri === 'oauth/token' => $method === 'POST',
                $uri === 'specification' => $method === 'GET',
                $uri === '.well-known/security.txt' => $method === 'GET',
                // The browser stage's fixture address and its client return page, which
                // are registered in the testing environment only.
                $uri === 'stage/fixtures/{fixture}/{method}' => $method === 'POST',
                $uri === 'stage/clientReturns/{name}' => $method === 'GET',
                default => in_array($method.' '.$uri, self::SIGN_IN_PAGES, true),
            };
            if (! $accounted) {
                $unaccounted[] = $method.' '.$uri;
            }
        }

        $this->assertSame([], $unaccounted);
    }

    /**
     * Where the operations' routes differ from the tables.
     *
     * @param  list<Route>  $routes  The operations' routes.
     * @param  array<string, Row>  $tables  Each operation's row, with the table it is in under `table`.
     * @return list<string> One line for each difference.
     */
    private function differences(array $routes, array $tables): array
    {
        $operations = $this->app->make(OperationDeclarations::class);
        $differences = [];
        foreach ($routes as $route) {
            $declared = $operations->read($route);
            $id = $declared->operationId;
            $tag = self::tagOf($declared);
            $row = $tables[$id] ?? null;
            unset($tables[$id]);
            if ($row === null) {
                $differences[] = "{$id}: has no row in tests/Unit/Api/Declarations/{$tag}.php";

                continue;
            }
            if ($row['table'] !== $tag) {
                $differences[] = "{$id}: has its row in Declarations/{$row['table']}.php, where its tag's table is {$tag}.php";
            }
            foreach (self::facts($declared) as $fact => $value) {
                $said = array_key_exists($fact, $row) ? $row[$fact] : self::LEFT_OUT[$fact] ?? null;
                if ($said !== $value) {
                    $differences[] = "{$id}: {$fact} is ".self::text($value).', where its row says '.self::text($said);
                }
            }
            $differences = [...$differences, ...$this->includeDifferences($id, $row['includable'] ?? [])];
        }
        foreach ($tables as $id => $row) {
            $differences[] = "{$id}: has a row in tests/Unit/Api/Declarations/".$row['table'].'.php and no operation';
        }

        return $differences;
    }

    /**
     * Where a read's includes differ from its row.
     *
     * @param  string  $id  The read's operation id.
     * @param  array<string, array<string, mixed>>  $rows  The row's includes, by name.
     * @return list<string> One line for each difference.
     */
    private function includeDifferences(string $id, array $rows): array
    {
        $differences = [];
        foreach ($this->app->make(RecordIncludes::class)->of($id) as $include) {
            $name = (string) $include->name()->value;
            $row = $rows[$name] ?? null;
            unset($rows[$name]);
            if ($row === null) {
                $differences[] = "{$id}: its include {$name} has no row";

                continue;
            }
            $scopes = array_map(static fn (TokenScope $scope): string => $scope->value, $include->scopes());
            sort($scopes);
            $facts = ['permission' => $include->permission()->value, 'reauthentication' => $include->reauthentication()->value, 'scopes' => $scopes, 'statements' => $include->statements()];
            if ($include->continuedBy() !== null) {
                $facts += ['size' => $include->size(), 'continuedBy' => $include->continuedBy()];
            }
            foreach ([...$facts, ...array_diff_key($row, $facts)] as $fact => $value) {
                $said = $row[$fact] ?? null;
                $is = $facts[$fact] ?? null;
                if ($said !== $is) {
                    /** @var array<mixed>|bool|int|string|null $said */
                    $differences[] = "{$id}: its include {$name} has {$fact} ".self::text($is).', where its row says '.self::text($said);
                }
            }
        }
        foreach (array_keys($rows) as $name) {
            $differences[] = "{$id}: its row's include {$name} is no include";
        }

        return $differences;
    }

    /**
     * What an operation declares, as its row writes it.
     *
     * @param  OperationDeclaration  $declared  The operation's declarations, read from its route.
     * @return array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus: ?int, firstParty: bool, ownTransactions: bool, rateLimitTarget: ?string, idempotencyKeyRequired: bool}
     */
    private static function facts(OperationDeclaration $declared): array
    {
        $scopes = array_map(static fn (TokenScope $scope): string => $scope->value, $declared->scopes);
        sort($scopes);
        $refusals = array_map(static fn (RefusalCode $code): string => $code->value, $declared->refusals);
        sort($refusals);
        $classes = array_map(static fn (VisibilityClass $class): string => $class->value, $declared->pathPersonClasses);
        sort($classes);

        return [
            'permission' => $declared->permission->value ?? CheckPermission::PUBLIC,
            'rateLimitClass' => $declared->rateLimitClass->value,
            'reauthentication' => $declared->reauthentication->value,
            'scopes' => $scopes,
            'ownRecords' => $declared->ownRecordsOnly,
            'namesPerson' => $declared->namesPathPerson,
            'pathPersonClasses' => $classes,
            'idempotencyKey' => $declared->takesIdempotencyKey,
            'refusals' => $refusals,
            'answerStatus' => $declared->answerStatus,
            'firstParty' => $declared->firstParty,
            'ownTransactions' => $declared->keepsOwnTransactions,
            'rateLimitTarget' => $declared->rateLimitTarget?->text(),
            'idempotencyKeyRequired' => $declared->requiresIdempotencyKey,
        ];
    }

    /**
     * The table an operation's row belongs in: its controller's folder, which is its tag.
     *
     * @param  OperationDeclaration  $declared  The operation's declarations.
     */
    private static function tagOf(OperationDeclaration $declared): string
    {
        $parts = explode('\\', $declared->controller);

        return $parts[count($parts) - 2] ?? '';
    }

    /**
     * Every row of every table, by operation id, each with the table it is in under `table`.
     *
     * @return array<string, Row>
     */
    private static function tables(): array
    {
        $rows = [];
        $files = glob(__DIR__.'/Declarations/*.php') ?: [];
        sort($files);
        foreach ($files as $file) {
            $table = basename($file, '.php');
            $operations = constant('Tests\\Unit\\Api\\Declarations\\'.$table.'::OPERATIONS');
            self::assertIsArray($operations);
            foreach ($operations as $id => $row) {
                self::assertIsArray($row);
                self::assertArrayNotHasKey((string) $id, $rows, "{$id} has a row in two tables.");
                $rows[(string) $id] = ['table' => $table, ...$row];
            }
        }

        /** @var array<string, Row> $rows */
        return $rows;
    }

    /**
     * A value as a difference shows it.
     *
     * @param  array<mixed>|bool|int|string|null  $value  A row's value: text, a flag, a status, a list of text, or null for none.
     */
    private static function text(array|bool|int|string|null $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES);
    }
}
