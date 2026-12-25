<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\MembershipStatus;
use App\ApiClient\Omitted;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Memberships\PlanInput;
use App\Http\Controllers\Admin\People\PersonInput;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\SignIn\SignedInSession;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Words;
use App\Support\Api\ShownRefusal;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeAuthorizationServer;
use Tests\Support\FixedClock;
use Tests\Support\MemoryLogger;
use Tests\Support\MemorySignInStore;
use Tests\Support\ScriptedApi;

/**
 * The admin screens' shared support: the menu's offers, who is calling read once and held, a form's faults given to the
 * form alone, one store carrying a refusal and a done sentence to every type of page, and the person and plan forms
 * sending what was typed.
 */
final class AdminSupportTest extends TestCase
{
    private const string ME = 'MeMeMeMe';

    public function test_the_menu_offers_an_entry_with_no_permission_to_all_and_one_with_permissions_to_a_holder_of_any(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Home', 'admin.home'));
        $menu->add(new AdminMenuEntry('People', 'admin.people.index', 'listPeople'));
        $menu->add(new AdminMenuEntry('Plans', 'admin.plans.index', 'listPlans', 'createPlan', 'changePlan'));

        $labels = static fn (array $entries): array => array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $entries);

        $this->assertSame(['Home'], $labels($menu->entriesFor(static fn (PermissionKey|string $operation): bool => false)));
        $this->assertSame(['Home', 'Plans'], $labels($menu->entriesFor(static fn (PermissionKey|string $operation): bool => $operation === 'createPlan')));
        $this->assertSame(['Home', 'People', 'Plans'], $labels($menu->entriesFor(static fn (PermissionKey|string $operation): bool => true)));
    }

    public function test_access_reads_the_token_once_and_holds_the_keys_it_names(): void
    {
        $api = $this->signedInApi(['members.person.identify', 'members.personList.view', 'system.taskList.view']);
        $access = new CurrentPerson(new ApiClient($api), self::signedIn(), new MemoryLogger);

        $this->assertTrue($access->mayCall('listPeople'));
        $this->assertTrue($access->mayCall('readTaskList'));
        $this->assertFalse($access->mayCall('createPerson'));
        $this->assertSame(self::ME, $access->id());

        $this->assertCount(1, $api->callsTo('GET', '/api/v1/tokens/current'));
        $this->assertSame([], $api->callsTo('GET', '/api/v1/people/'.self::ME.'/permissions'));
    }

    public function test_access_holds_nothing_when_the_api_refuses_and_logs_why_once(): void
    {
        $api = (new ScriptedApi)->respond('GET', '/api/v1/tokens/current', 503, ['error' => ['code' => 'unavailable', 'message' => 'Try again.', 'devMessage' => 'Down for a moment.', 'fields' => new \stdClass]]);
        $log = new MemoryLogger;
        $access = new CurrentPerson(new ApiClient($api), self::signedIn(), $log);

        $this->assertFalse($access->mayCall('listPeople'));
        $this->assertFalse($access->mayCall('readTaskList'));
        $this->assertCount(1, $api->callsTo('GET', '/api/v1/tokens/current'));
        $this->assertTrue($log->has('info', 'The person\'s permissions could not be read, so no admin screen that needs one is offered'));
    }

    public function test_form_faults_give_a_refusal_only_to_the_form_it_answered(): void
    {
        $session = new Store('test', new ArraySessionHandler(1));
        $session->put(AdminFeedback::REFUSAL, ['form' => 'details', 'code' => 'invalidArgument', 'message' => 'Look again.', 'fields' => ['email' => 'Not an address.', 3 => 'dropped']]);
        $session->put(AdminFeedback::DONE, 'Saved.');

        $faults = FormFaults::fromSession($session);

        $this->assertSame('Look again.', $faults->refusalFor('details')?->message);
        $this->assertNull($faults->refusalFor('name'));
        $this->assertSame('Not an address.', $faults->fieldFor('details', 'email'));
        $this->assertNull($faults->fieldFor('name', 'email'));
        $this->assertSame(['email' => 'Not an address.'], $faults->refusal?->fields);
        $this->assertSame('Saved.', $faults->done);
        $this->assertNull($faults->pageRefusal(), 'A refusal of one form is not the page\'s.');
        $this->assertNull(FormFaults::fromSession(new Store('test', new ArraySessionHandler(1)))->refusal);
    }

    public function test_one_store_carries_a_refusal_and_a_done_sentence_to_every_type_of_page(): void
    {
        $session = new Store('test', new ArraySessionHandler(1));
        $session->start();
        $feedback = new AdminFeedback($session);

        $feedback->refused(new ShownRefusal('invalidArgument', 'Look again.', ['email' => 'Not an address.']), 'details');
        $feedback->done('Saved.');

        $this->assertSame('Look again.', $feedback->refusal()?->message, 'A page of one form reads it.');
        $this->assertSame('Look again.', FormFaults::fromSession($session)->refusalFor('details')?->message, 'A page of several forms reads it beside its form.');
        $this->assertSame('Saved.', $feedback->notice());
        $this->assertSame('Saved.', FormFaults::fromSession($session)->done);
        $this->assertSame([AdminFeedback::REFUSAL, AdminFeedback::DONE], $session->get('_flash.new'), 'Two keys, flashed for the next page, and no others.');

        $feedback->refused(new ShownRefusal('notFound', 'Not there.', []));
        $this->assertSame('Not there.', $feedback->refusal()?->message);
        $this->assertNull(FormFaults::fromSession($session)->refusalFor('details'), 'A refusal of a page\'s one form is no form\'s of several.');
        $this->assertSame('Not there.', FormFaults::fromSession($session)->pageRefusal()?->message, 'It is kept as the page\'s own, for the top of the page.');
    }

    public function test_words_read_a_contract_value_and_money(): void
    {
        $this->assertSame('Chat direct message', Words::of('chatDirectMessage'));
        $this->assertSame('Grace', Words::of(MembershipStatus::Grace));
        $this->assertSame('Paid through', Words::of('-paidThrough'));
    }

    public function test_a_person_form_sends_an_empty_part_as_none_and_keeps_what_was_typed(): void
    {
        $input = new PersonInput(Request::create('/', 'POST', [
            'email' => '',
            'postalAddress' => ['lines' => ['', 'Second line', ''], 'city' => '', 'region' => '', 'postalCode' => '', 'country' => ''],
            'emergencyContact' => ['name' => 'Kin', 'phone' => '', 'relationship' => ''],
        ]));

        $this->assertNull($input->textOrNone('email'));
        $this->assertSame('', $input->text('phone'));
        $this->assertSame(['Second line'], $input->postalAddress()?->lines);
        $this->assertSame('', $input->postalAddress()->city);
        $this->assertSame(Omitted::Field, $input->emergencyContact()?->relationship);
        $this->assertNull((new PersonInput(Request::create('/', 'POST', [])))->postalAddress());
        $this->assertNull((new PersonInput(Request::create('/', 'POST', [])))->emergencyContact());
    }

    public function test_a_plan_form_that_cannot_be_sent_names_each_field_at_fault(): void
    {
        $refused = (new PlanInput(Request::create('/', 'POST', ['price' => ['amount' => '1.505', 'currency' => 'USD'], 'peopleCovered' => '2', 'gracePeriodDays' => '', 'term' => 'weekly'])))->toCreate();

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('invalidArgument', $refused->error->code);
        $this->assertSame(['price.amount', 'gracePeriodSeconds', 'term'], array_keys($refused->error->fields));

        $change = (new PlanInput(Request::create('/', 'POST', ['name' => 'A', 'price' => ['amount' => '10', 'currency' => 'EUR'], 'peopleCovered' => '3', 'gracePeriodDays' => '2', 'term' => 'yearly', 'publicCanBuy' => '1'])))->toChange();
        $this->assertNotInstanceOf(Refusal::class, $change);
        $this->assertNotNull($change);
        $this->assertSame(['name' => 'A', 'price' => ['amount' => 1000, 'currency' => 'EUR'], 'term' => 'yearly', 'peopleCovered' => 3, 'gracePeriodSeconds' => 172800, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null], $change->toArray());
    }

    /**
     * A moment as the API writes it, some time from now.
     *
     * @param  string  $relative  How far from now, as PHP reads it.
     */
    private static function at(string $relative): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify($relative)->format('Y-m-d\\TH:i:s\\Z');
    }

    /**
     * A browser's sign-in, with a token that is not due for renewal.
     */
    private static function signedIn(): SignedInSession
    {
        $clock = new FixedClock(CarbonImmutable::now('UTC'));
        $store = new MemorySignInStore;
        $store->signIn(new TokenGrant('access', 'refresh', $clock->now()->getTimestamp() + 600));

        return new SignedInSession($store, new FakeAuthorizationServer, $clock);
    }

    /**
     * An API that says the token stands for {@see ME}.
     *
     * @param  list<string>  $held  The permission keys it says they hold.
     */
    private function signedInApi(array $held): ScriptedApi
    {
        return (new ScriptedApi)->always('GET', '/api/v1/tokens/current', 200, [
            'etag' => '"rd3a780dfaab12c2c5deb32c9cb6ecb8b"',
            'person' => ['id' => self::ME, 'etag' => '"r14cbef4914d674cb79da93180264545f"', 'name' => 'Sample Person'],
            'signInAddress' => null,
            'grantedPermissions' => $held,
            'clientId' => null,
            'personalTokenId' => null,
            'scopes' => ['everything'],
            'issuedAt' => self::at('-10 days'),
            'expiresAt' => self::at('+10 minutes'),
            'signInSessionId' => null,
            'factors' => [],
            'rolePowersLive' => true,
            'rolePowersUntil' => null,
            'teaching' => false,
            'schedulesSessions' => false,
            'onFamilyAccount' => false, 'member' => false, 'photoUrl' => null,
        ]);
    }
}
