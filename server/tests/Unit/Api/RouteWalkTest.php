<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\People\PersonInclude;
use App\Enums\Recovery\RecoveryCaseInclude;
use App\Enums\Registrations\RegistrationInclude;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\NoKeyYet;
use App\Http\Middleware\RequireIfMatch;
use App\Services\Includes\RecordIncludes;
use App\Services\Recovery\RecoveryCaseMessagesInclude;
use App\Services\Recovery\RecoveryCaseNotesInclude;
use App\Services\Registrations\RegistrationMessagesInclude;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\TokenChoice;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\KeyCensus;
use Tests\Support\Api\RouteWalk;
use Tests\Support\Includes\SampleInclude;
use Tests\Support\Includes\SampleRecordInclude;
use Tests\TestCase;

/**
 * Every operation of the server declares itself whole, and every route on the server is one the census
 * accounts for (SEC-1, SEC-7, API-10).
 */
#[Group('rules')]
final class RouteWalkTest extends TestCase
{
    /** The sign-in pages, each by its method and path (routes/signIn/pages.php and secondFactor.php). */
    private const array SIGN_IN_PAGES = [
        'GET signIn',
        'POST signIn/password',
        'POST signIn/passkey',
        'GET signIn/link',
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

        $this->assertSame([], $walk->findings($walk->load(base_path('routes/api')), true));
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

        // Every other action asks a standing reauthentication (SEC-59).
        $this->assertSame(['beginAuthenticatorSetUp', 'beginPasskeySetUp', 'makeRecoveryCodes', 'removeAuthenticator', 'removePasskey', 'requestOwnSignInAddressChange', 'setOwnPassword'], $each);
    }

    public function test_the_walk_fails_include_on_a_list_and_a_list_include_continued_by_what_does_not_continue_it(): void
    {
        $walk = new RouteWalk($this->app);
        $includes = new RecordIncludes;
        $give = static fn (object $record, Caller $caller): object => new \stdClass;
        $includes->add(SampleInclude::First, static fn (): RecordInclude => new SampleRecordInclude(SampleInclude::First, Permission::MembersPersonListView, $give, continuedBy: 'listPersonMessages'));
        $includes->add(PersonInclude::Messages, static fn (): RecordInclude => new SampleRecordInclude(PersonInclude::Messages, Permission::MessagesMessageView, $give, continuedBy: 'listPersonMemberships'));
        $includes->add(PersonInclude::Agreements, static fn (): RecordInclude => new SampleRecordInclude(PersonInclude::Agreements, Permission::MembersAgreementSignatureView, $give, continuedBy: 'readHousehold'));
        $includes->add(RecoveryCaseInclude::Messages, fn (): RecordInclude => $this->app->make(RecoveryCaseMessagesInclude::class));
        $includes->add(RecoveryCaseInclude::Notes, fn (): RecordInclude => $this->app->make(RecoveryCaseNotesInclude::class));
        $includes->add(RegistrationInclude::Messages, fn (): RecordInclude => $this->app->make(RegistrationMessagesInclude::class));
        $this->swap(RecordIncludes::class, $includes);

        $findings = $walk->findings($walk->load(base_path('routes/api')), true);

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
        $this->assertSame($walked, $served, 'An operation registered anywhere but a route file is walked by nothing.');
    }

    public function test_the_walk_finds_an_operation_declared_twice_a_missing_declaration_a_misnamed_controller_and_an_unresolved_parameter(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('GET|HEAD api/v1/health: is declared twice', $findings);
        $this->assertContains('GET|HEAD api/v1/health: declares no reauthentication', $findings);
        $this->assertContains('GET|HEAD api/v1/unplanned/{unplannedId}: nothing resolves the path parameter unplannedId', $findings);
        $this->assertContains('GET|HEAD api/v1/health: names the controller Tests\\Support\\Api\\People\\ReadSampleStatus, which is not App\\Http\\Controllers\\Api\\<Tag>\\<OperationId>', $findings);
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
        $this->assertContains("GET|HEAD api/v1/markedWithAnotherWord: declares its rate limit class with the word 'countsEverything', where it takes only countsMarkedResponses", $findings);
    }

    public function test_the_walk_fails_a_key_kept_on_a_put_a_record_made_with_none_and_a_secret_shown_once_kept(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('PUT api/v1/keptOnPut: declares KeepIdempotency on a PUT, which is safe to repeat by what it is: only a POST takes an idempotency key', $findings);
        $this->assertContains('readSampleStatus: makes a record and does not keep idempotency, so a second press makes a second one', $findings);
        $this->assertContains('makeSampleFeedUrl: keeps idempotency, and its answer CalendarFeedUrl carries a value marked SensitiveParameter, a secret shown once, which a kept answer would hold', $findings);
    }

    public function test_the_walk_fails_each_reason_for_no_tag_given_where_it_is_not_true(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('readSampleStatus: takes no tag as makesRecord, which is not true of a PUT of api/v1/sampleMadeByPut', $findings);
        $this->assertContains('readSampleStatus: takes no tag as setMember, which is not true of a POST of api/v1/sampleSet/merge', $findings, 'A POST to a custom method ends on no set.');
        $this->assertContains('readSampleStatus: takes no tag as safeToRepeat, which is not true of a PATCH of api/v1/sampleRepeated', $findings);
        $this->assertContains('readSampleStatus: takes no tag as namesNoRecord, which is not true of a DELETE of api/v1/sampleNamed/current', $findings);
        $this->assertContains('readSampleStatus: takes no tag as ownCredential, which is not true of a DELETE of api/v1/sampleCredential', $findings);
        $this->assertContains('readSampleStatus: takes no tag as lastWriteWins, which is not true of a POST of api/v1/sampleLastWrite', $findings);
        $this->assertNotContains('readSampleStatus: takes no tag as namesNoRecord, which is not true of a PUT of api/v1/keptOnPut', $findings, 'A path with no id and no current names no record.');
    }

    public function test_the_walk_fails_an_id_that_does_not_begin_with_its_methods_word_or_its_verbs_first_word_or_begins_with_a_barred_word(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('readSampleStatus: the id of a PUT begins set', $findings);
        $this->assertContains('readSampleStatus: the id of a PATCH begins change', $findings);
        $this->assertContains("readSampleStatus: a custom method's id begins with the first word of its path's verb merge, merge", $findings);
        $this->assertContains('putSketchPicture: no id begins put', $findings);
        $this->assertContains('forgetSamplePerson: the id of a DELETE begins remove, retire, revoke, end, clear', $findings);
    }

    public function test_the_walk_fails_a_post_to_a_collection_that_answers_neither_201_nor_202_and_a_delete_that_takes_a_field(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('readSampleStatus: a POST to the collection sampleRows answers 201 with the row it made, or 202', $findings);
        $this->assertNotContains('readSampleStatus: a POST to the collection sampleRowsMade answers 201 with the row it made, or 202', $findings, 'A POST that answers 201 holds.');
        $this->assertNotContains('readSampleStatus: a POST to the collection merge answers 201 with the row it made, or 202', $findings, 'A custom method ends on its verb, on no collection.');
        $this->assertContains('aimSample: a DELETE takes nothing but its address, and its request declares the field code', $findings);
        $this->assertContains('aimSample: a DELETE takes nothing but its address, and its request declares the field address', $findings);
        $this->assertNotContains('takeSampleSecret: a DELETE takes nothing but its address, and its request declares the field password', $findings, 'A secret input is the one field a DELETE takes.');
        $this->assertSame(['addMembershipPerson', 'receiveIncomingWebhook', 'signPurchaseAgreement', 'signSignatureRequestAgreement'], array_keys(RouteWalk::POSTS_LET_THROUGH), 'The POSTs to a collection let through, each with its reason.');
    }

    public function test_the_walk_fails_a_read_that_answers_items_and_no_page_but_for_a_capped_lookup(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('readSampleMatches: it answers items, and no page of a list with nextCursor', $findings);
        $this->assertSame(['listSessionRegistrationMatches'], array_keys(RouteWalk::CAPPED_LOOKUPS), 'The one lookup a protection caps.');
    }

    public function test_the_walk_fails_an_operation_open_to_a_personal_token_that_answers_a_secret_or_acts_on_the_callers_own_sign_in(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('makeSampleFeedUrl: its answer CalendarFeedUrl carries a value marked SensitiveParameter, and it neither declares ChangesCredentials nor is on the list of operations open to a personal token and a key with its reason', $findings);
        $this->assertContains('listSampleFeedUrls: its answer SampleFeedUrls, through CalendarFeedUrl carries a value marked SensitiveParameter, and it neither declares ChangesCredentials nor is on the list of operations open to a personal token and a key with its reason', $findings, 'A secret below the answer\'s top level is found.');
        $this->assertContains('forgetSamplePerson: acts on the caller\'s own sign-in, and it neither declares ChangesCredentials nor is on the list of operations open to a personal token and a key with its reason', $findings);
    }

    public function test_exactly_the_thirteen_operations_that_change_how_a_person_signs_in_or_make_a_credential_are_closed_and_each_scope_but_everything_is_a_links_or_a_hand_overs(): void
    {
        $walk = new RouteWalk($this->app);
        $operations = $this->app->make(OperationDeclarations::class);
        $closed = [];
        foreach ($walk->load(base_path('routes/api')) as $route) {
            $declared = $operations->read($route);
            if ($declared->credentialChange !== null) {
                $closed[$declared->operationId] = $declared->credentialChange->value;
            }
        }
        ksort($closed);

        $this->assertSame([
            'beginAuthenticatorSetUp' => 'secondFactor', 'beginPasskeySetUp' => 'secondFactor',
            'confirmAuthenticatorSetUp' => 'secondFactor', 'makeIntegrationKey' => 'tokenOrKey', 'makePersonalToken' => 'tokenOrKey',
            'makeRecoveryCodes' => 'secondFactor', 'registerPasskey' => 'secondFactor', 'removeAuthenticator' => 'secondFactor',
            'removePasskey' => 'secondFactor', 'replaceIntegrationKey' => 'tokenOrKey', 'requestOwnSignInAddressChange' => 'signInAddress',
            'setOwnPassword' => 'password', 'setTemporaryPassword' => 'password',
        ], $closed);
        foreach (TokenScope::cases() as $scope) {
            $this->assertTrue($scope === TokenScope::Everything || $scope->issuedForOneRecord() || $scope->isChoice(), $scope->value);
        }
    }

    public function test_every_operation_open_to_a_personal_token_falls_into_exactly_one_entry_of_the_choice_and_every_entry_includes_one(): void
    {
        $walk = new RouteWalk($this->app);

        $this->assertSame([], RouteWalk::choiceFindings($this->app->make(OperationDeclarations::class), $walk->load(base_path('routes/api')), true));
        $this->assertSame(['everything', 'membersRead', 'membersChange', 'moneyRead', 'moneyChange', 'eventsRead', 'eventsChange', 'certificationsRead', 'certificationsChange', 'accessRead', 'accessChange', 'messagesRead', 'messagesChange', 'reportsRead', 'reportsChange', 'systemRead', 'systemChange', 'rolePowers'], array_values(array_map(
            static fn (TokenScope $scope): string => $scope->value,
            array_filter(TokenScope::cases(), static fn (TokenScope $scope): bool => $scope === TokenScope::Everything || $scope->isChoice()),
        )), 'The choice is everything and seventeen entries.');
    }

    public function test_the_walk_fails_an_operation_that_falls_into_no_entry_and_an_entry_that_includes_none(): void
    {
        $walk = new RouteWalk($this->app);
        $operations = $this->app->make(OperationDeclarations::class);
        $routes = $walk->load(base_path('routes/api'));
        $none = static fn (OperationDeclaration $declared): array => $declared->operationId === 'listPersonalTokens' ? [] : [TokenChoice::entryFor($declared->permission ?? Permission::MembersSignInMineView, $declared->method !== 'GET')];
        $wrong = static fn (OperationDeclaration $declared): array => $declared->operationId === 'listPersonalTokens' ? [TokenScope::MoneyRead] : [TokenChoice::entryFor($declared->permission ?? Permission::MembersSignInMineView, $declared->method !== 'GET')];

        $this->assertSame(["listPersonalTokens: is open to a personal token and does not fall into exactly the one entry of a personal token's choice its permission's area and its method give"], RouteWalk::choiceFindings($operations, $routes, true, $none));
        $this->assertSame(["listPersonalTokens: is open to a personal token and does not fall into exactly the one entry of a personal token's choice its permission's area and its method give"], RouteWalk::choiceFindings($operations, $routes, true, $wrong));
        $signIn = array_values(array_filter($routes, static fn (Route $route): bool => str_contains($route->uri(), '/personalToken')));
        $this->assertContains("the entry moneyChange of a personal token's choice includes no operation", RouteWalk::choiceFindings($operations, $signIn, true));
        $this->assertSame([], RouteWalk::choiceFindings($operations, $signIn, false), 'Some of the routes need not reach every entry.');
    }

    public function test_the_committed_contract_lists_a_key_alone_on_every_operation_open_to_it_and_marks_no_permission_against_keys(): void
    {
        $contract = json_decode((string) file_get_contents(base_path('../api/openapi.json')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([], RouteWalk::keyFindings($contract));
    }

    public function test_the_walk_fails_an_operation_that_lists_no_key_alone_and_a_permission_marked_against_keys(): void
    {
        $person = ['personToken' => []];
        $beside = ['personToken' => [], 'integrationKey' => []];
        $alone = ['integrationKey' => []];
        $contract = [
            'paths' => [
                '/api/v1/sketches' => [
                    'get' => ['operationId' => 'listSketches', 'security' => [$person, $beside]],
                    'post' => ['operationId' => 'createSketch', 'security' => [$person, $beside, $alone]],
                ],
                '/api/v1/sketchSignIns' => ['post' => ['operationId' => 'signInToSketch', 'x-firstParty' => true, 'security' => [$beside]]],
                '/api/v1/sketchKeys' => ['post' => ['operationId' => 'makeSketchKey', 'x-credentialChange' => 'tokenOrKey', 'security' => [$person, $beside]]],
                '/api/v1/sketchTypes' => ['get' => ['operationId' => 'listSketchTypes', 'security' => [[], $alone]]],
            ],
            'x-catalogues' => ['permissions' => [
                'sketch.view' => ['area' => 'system', 'action' => 'view', 'mayBeLimitedTo' => ['area']],
                'sketch.edit' => ['area' => 'system', 'action' => 'edit', 'keyRefused' => true],
            ]],
        ];

        $this->assertSame([
            'listSketches: asks a permission and is neither first-party nor closed to delegated credentials, and its security does not list a key alone',
            'the permission sketch.edit carries the mark keyRefused, which is no mark the catalogue may carry: no mark keeps a permission from a key',
        ], RouteWalk::keyFindings($contract));
    }

    public function test_every_operation_that_does_not_yet_serve_a_key_alone_is_a_row_of_the_census_and_every_row_holds(): void
    {
        $walk = new RouteWalk($this->app);

        $this->assertSame([], $walk->keyCensusFindings($walk->load(base_path('routes/api'))));
    }

    public function test_the_census_fails_a_step_without_a_row_a_row_without_its_step_a_fact_a_role_gives_a_missing_file_and_a_row_added(): void
    {
        $walk = new RouteWalk($this->app);
        $routes = $walk->load(base_path('routes/api'));
        // No operation declares the step once every one serves a key, so one is given it here, by hand.
        $operations = $this->app->make(OperationDeclarations::class);
        foreach ($routes as $route) {
            if ($operations->operationId($route) === 'approvePersonEarning') {
                $route->middleware(NoKeyYet::class);
            }
        }
        $rows = KeyCensus::ROWS;
        $rows[] = ['listRoles', 'app/Http/Controllers/Api/Roles/ListRoles.php', 'D'];
        $rows[] = ['listPermissions', 'app/Http/Controllers/Api/Roles/ListPermissions.php', 'D'];
        $rows[] = ['approvePersonEarning', 'app/Http/Controllers/Api/InstructorPay/ApprovePersonEarning.php', 'fact'];
        $rows[] = ['takeItem', 'app/Http/Controllers/Api/RecurringItems/NoSuchFile.php', 'fact'];

        $findings = $walk->keyCensusFindings($routes, $rows);

        $this->assertContains('approvePersonEarning: declares NoKeyYet and is not in the census, which only shrinks', $findings);
        $this->assertContains('listRoles: no longer declares NoKeyYet, so its census row goes', $findings);
        $this->assertContains('approvePersonEarning: its census row is a fact, and a role gives money.personEarning.approve, so a key may hold it', $findings);
        $this->assertContains('approvePersonEarning: its census row is a fact, and it declares NoKeyYet, which no key reaches', $findings);
        $this->assertContains('the census row of takeItem names app/Http/Controllers/Api/RecurringItems/NoSuchFile.php, which is not there', $findings);
        $held = count(array_filter($rows, static fn (array $row): bool => $row[2] === 'D'));
        $this->assertContains("the census holds {$held} rows of D, more than the ".KeyCensus::LIMITS['D'].' it may: a row is never added', $findings);
        $this->assertContains('the census holds 16 rows of fact, more than the 14 it may: a row is never added', $findings);
    }

    public function test_every_write_declares_whether_it_takes_its_records_tag(): void
    {
        $walk = new RouteWalk($this->app);

        $this->assertSame([], $walk->ifMatchFindings($walk->load(base_path('routes/api'))));
    }

    public function test_the_walk_fails_a_write_declaring_neither_and_a_tag_of_a_record_nothing_answers(): void
    {
        $walk = new RouteWalk($this->app);
        $routes = $walk->load(base_path('routes/api'));
        $operations = $this->app->make(OperationDeclarations::class);
        // Writes that take no tag for good, their declarations put by hand where each case needs them.
        foreach ($routes as $route) {
            match ($operations->operationId($route)) {
                'addWebhookSubscription', 'replayWebhookDelivery' => self::redeclare($route, null),
                'replayIncomingWebhook' => self::redeclare($route, RequireIfMatch::of('incomingWebhookId')),
                'refuseIncomingWebhook' => self::redeclare($route, RequireIfMatch::of('noSuchRecord')),
                default => null,
            };
        }

        $findings = $walk->ifMatchFindings($routes);

        $this->assertContains('addWebhookSubscription: declares neither RequireIfMatch::of nor RequireIfMatch::none', $findings);
        $this->assertContains('replayWebhookDelivery: declares neither RequireIfMatch::of nor RequireIfMatch::none', $findings);
        $this->assertContains('replayIncomingWebhook: declares RequireIfMatch of incomingWebhookId, and no record\'s answer is registered for it', $findings);
        $this->assertContains('refuseIncomingWebhook: declares RequireIfMatch of noSuchRecord, which is neither a parameter of its path nor a record\'s registered name', $findings);
        $this->assertCount(4, $findings, 'Every write that declares a form of a record answered passes.');
    }

    /**
     * Put a route's declaration of the record's tag by hand: whatever it declares is taken away, and the one
     * given, where one is, is put in its place.
     *
     * @param  Route  $route  The route.
     * @param  ?string  $declaration  The middleware that declares it: `RequireIfMatch::of('broadcastId')`; null for none.
     */
    private static function redeclare(Route $route, ?string $declaration): void
    {
        $middleware = $route->getAction('middleware');
        $kept = array_values(array_filter(is_array($middleware) ? $middleware : [], static fn (mixed $one): bool => ! is_string($one) || ! str_starts_with($one, RequireIfMatch::class)));
        $route->setAction([...$route->getAction(), 'middleware' => $declaration === null ? $kept : [...$kept, $declaration]]);
        $route->computedMiddleware = null;
    }

    public function test_the_walk_fails_the_records_tag_declared_on_a_get_twice_outside_its_forms_and_beside_own_transactions(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('GET|HEAD api/v1/ifMatchOnRead: declares RequireIfMatch on a GET, which changes nothing', $findings);
        $this->assertContains('POST api/v1/ifMatchTwice: declares RequireIfMatch twice', $findings);
        $this->assertContains('POST api/v1/ifMatchOutOfForm: declares RequireIfMatch as none,whenever, where it takes of and a name, or none and a reason of makesRecord, setMember, safeToRepeat, namesNoRecord, ownCredential, lastWriteWins', $findings);
        $this->assertContains('POST api/v1/ifMatchOwnTransactions: declares RequireIfMatch of signInState beside KeepsOwnTransactions, and the tag is compared under the record\'s lock in the layer\'s one transaction', $findings);
    }

    public function test_the_walk_fails_an_operation_given_the_person_its_path_names_that_does_not_name_them(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('DELETE api/v1/people/{personId}/sampleNotes: is given the person its path names and does not name them: it declares neither addressesPerson nor an answer that is their record, and its permission is not one only the relationship own gives', $findings);
        $letOff = array_keys(RouteWalk::notNamingPerson());
        sort($letOff);
        $this->assertSame(['acceptWaitlistOffer', 'changeSavedView', 'clearRegistrationCompletion', 'clearRegistrationNoShow', 'closeFeedbackReport', 'endSessionWaitlistEntry', 'readFeedbackReport', 'readFeedbackReportNeighbors', 'readFeedbackReportScreenshot', 'readFeedbackReportVideo', 'readPersonCalendarFeed', 'readRegistrationPhoto', 'readSessionInstructorPhoto', 'readSessionWaitlistEntry', 'readWebsiteDirectoryEntry', 'readWebsiteDirectoryPhoto', 'removeFeedbackReport', 'removeSavedView', 'reopenFeedbackReport', 'setRegistrationNoShow'], $letOff, 'Only the website directory\'s two reads, a saved view\'s two writes, a place on a waitlist\'s three, a person\'s private calendar feed, the photos of a class\'s roster and of its instructors, three marks of a class\'s roster, and the four reads of a feedback report, each proven by its own test, are let off naming their path\'s person.');
    }

    public function test_the_walk_fails_a_filter_of_a_list_that_says_neither_what_it_reads_nor_is_on_the_list_of_those_everyone_sees(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('listSamples: its filter note says neither which field of a row it reads nor the permission that shows what it reads, and is not on the list of filters every caller of the list sees', $findings);
        $this->assertSame([], array_values(array_filter($findings, static fn (string $finding): bool => str_starts_with($finding, 'listSamples: its filter name'))), 'A filter that says the field it reads, and the order, pass.');
    }

    public function test_the_walk_fails_a_list_that_answers_no_page_and_a_page_answered_by_what_is_not_a_list(): void
    {
        $walk = new RouteWalk($this->app);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('listSampleFeedUrls: its id begins list, and it answers no page of a list with nextCursor', $findings);
        $this->assertContains('readSamplePage: it answers a page of a list, and its id does not begin list', $findings);
        $this->assertContains('readSamplePage: it answers a page of a list, and its request does not take the page\'s fields cursor, limit, returnTotalSize', $findings);
        $this->assertSame([], array_values(array_filter($findings, static fn (string $finding): bool => str_starts_with($finding, 'listSamples: it') && ! str_contains($finding, 'filter'))), 'A list that answers a page and takes its fields passes.');
    }

    public function test_every_filter_of_every_list_says_what_it_reads_and_each_let_off_is_a_filter_of_a_list_that_says_nothing(): void
    {
        $walk = new RouteWalk($this->app);
        $lists = $walk->listFilters($walk->load(base_path('routes/api')));

        $this->assertSame(['search', 'status', 'firstTermWaits', 'planId', 'suspended', 'hasSignIn', 'savedMethod', 'holdsCertificationsToEnter', 'registeredForProgramId', 'completedProgramId', 'notCompletedProgramId', 'hasComingRegistration'], $lists['listPeople']['filters']);
        $this->assertSame($lists['listPeople']['filters'], $lists['listPeople']['declared']);
        $this->assertTrue($lists['readPersonNeighbors']['sorted']);
        foreach (array_keys(RouteWalk::filtersEveryoneSees()) as $letOff) {
            [$operationId, $field] = explode(' ', $letOff);
            $this->assertArrayHasKey($operationId, $lists, "{$letOff} is not a filter of a list");
            $this->assertContains($field, $lists[$operationId]['filters'], "{$letOff} is not a filter of a list");
            $this->assertNotContains($field, $lists[$operationId]['declared'], "{$letOff} says what it reads, so it is not let off");
        }
        $letOff = array_keys(RouteWalk::filtersEveryoneSees());
        sort($letOff);
        $this->assertSame(['listDocuments certificationId', 'listDocuments programId', 'listItems programId', 'listPaymentPlugins use', 'listPluginSettingChoices list', 'listPluginSettingChoices search', 'listPlugins state', 'listSavedViews mine', 'listSearchGroups resultLimit', 'readDocumentNeighbors certificationId', 'readDocumentNeighbors programId', 'readItemNeighbors programId', 'readPluginNeighbors state'], $letOff, 'Only what a program and a certification carry, in the list of documents and a document\'s place in it, and the Store items a program lists, in the list of items and an item\'s place in it, which their reads give, the column of the payment settings a checkout asks, which the public list gives for each, a plugin\'s state, which its own read gives, in the list of plugins and a plugin\'s place in it, which of a plugin\'s lists its company is asked for and the words its names are searched by, and how many lines a group of the search answers are let off saying what they read.');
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
                // The server's root, which sends a browser to the first-party frontend's home (routes/signIn/root.php).
                $uri === '/' => $method === 'GET',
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
}
