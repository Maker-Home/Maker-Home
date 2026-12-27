<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;

/**
 * The admin's tax table, with the client faked: the classes with their rates and whether each is in force, nothing
 * taxed until a class is switched on with a rate in force, the class of each type of line and of each service, and the
 * forms that add a class, edit one, add a rate and put a type or a service in a class, each behind a reauthentication
 * (PAY-65 to PAY-72).
 */
final class TaxScreensTest extends AdminScreenTestCase
{
    /** Everything the treasurer does with the tax table. */
    private const array TREASURER = ['money.taxTable.view', 'money.taxClass.edit', 'members.item.create', 'members.item.edit'];

    public function test_the_table_says_nothing_is_taxed_and_shows_each_class_its_rates_and_the_class_of_each_type_and_service(): void
    {
        $this->travelTo(new \DateTimeImmutable(M::DAY.'T12:00:00Z'));
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/taxTable', 200, B::taxTable());
        $this->api->respond('GET', '/api/v1/taxClasses', 200, B::taxClasses(['taxes' => [
            ['name' => 'State sales tax', 'rateMillionths' => 60000, 'startsOn' => '2000-01-01'],
            ['name' => 'State sales tax', 'rateMillionths' => 75000, 'startsOn' => '2030-02-01'],
        ]]));
        $this->api->respond('GET', '/api/v1/items', 200, A::list([B::item('goods')]));

        $page = $this->get('/admin/taxes');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Tax rates');
        $page->assertSee('Nothing is taxed now.');
        $page->assertSeeInOrder(['Goods', 'Not taxed', 'Edit', 'Add a rate', 'State sales tax', '6%', 'In force', 'State sales tax', '7.5%', 'Starts later']);
        $page->assertSeeInOrder(['Types of invoice line', 'Membership dues', 'Not taxed', 'Materials fee', 'Goods', 'Items', 'Sample Cubby', 'Goods']);
        $page->assertSee('data-testid="addClass"', false)->assertSee('href="http://localhost/admin/taxes/line-types/materialsFee/edit"', false);
    }

    public function test_a_class_switched_on_with_a_rate_in_force_is_named_as_taxed_now(): void
    {
        $this->signInHolding(['money.taxTable.view']);
        $this->api->respond('GET', '/api/v1/taxTable', 200, B::taxTable());
        $this->api->respond('GET', '/api/v1/taxClasses', 200, B::taxClasses(['taxed' => true, 'advisedBy' => 'The accountant']));

        $page = $this->get('/admin/taxes');

        $page->assertSee('Tax is charged now on the lines of: Goods.')->assertSee('Set on the advice of The accountant.');
        $page->assertSee('Which class each item is in is shown to a person who may manage items.');
        foreach (['editClass', 'addRate', 'addClass', 'editLineType'] as $control) {
            self::assertControlDisabled($page, $control);
        }
        $this->assertCount(0, $this->api->callsTo('GET', '/api/v1/items'));
        $this->assertControlsDisabledNotLeftOut('/admin/taxes', [PermissionKey::MoneyTaxTableView], function (): void {
            $this->api->respond('GET', '/api/v1/taxTable', 200, B::taxTable());
            $this->api->respond('GET', '/api/v1/taxClasses', 200, B::taxClasses(['taxed' => true, 'advisedBy' => 'The accountant']));
            $this->api->respond('GET', '/api/v1/items', 200, A::list([]));
        });
    }

    public function test_the_table_is_refused_in_the_apis_words(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', '/api/v1/taxTable', 403, A::refusal('permissionMissing', 'You may not view the tax table. Ask for a role that holds the permission.', permission: 'money.taxTable.view'));
        $this->api->respond('GET', '/api/v1/taxClasses', 403, A::refusal('permissionMissing', 'You may not view the tax table. Ask for a role that holds the permission.', permission: 'money.taxTable.view'));

        $page = $this->get('/admin/taxes');

        $page->assertSee('You may not view the tax table. Ask for a role that holds the permission.');
        self::assertMenuDisables($page, 'Tax rates');
    }

    public function test_a_class_is_added_with_a_key_made_from_its_name_and_never_over_one_there_is(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/taxTable', 200, B::taxTable());
        $this->api->fallback('GET', '/api/v1/taxClasses', 200, B::taxClasses());
        $this->api->respond('PUT', '/api/v1/taxClasses/goods2', 200, B::taxClass(['key' => 'goods2', 'name' => 'Goods', 'taxes' => []]));

        self::assertAdminPage($this->get('/admin/taxes/classes/new'));
        $this->post('/admin/taxes/classes', ['etag' => '"rTestTag"', 'name' => 'Goods'])->assertRedirect('http://localhost/admin/taxes');

        $this->assertSame(['name' => 'Goods', 'taxed' => false], $this->api->callsTo('PUT', '/api/v1/taxClasses/goods2')[0]['body']);
        $this->assertNull(session('admin.done'));
    }

    public function test_a_class_switched_on_sends_its_advice_through_a_reauthentication(): void
    {
        $this->signInHolding(self::TREASURER);
        $from = '/admin/taxes/classes/goods/edit';

        $again = $this->sendThroughReauthentication('PUT', '/api/v1/taxClasses/goods', 200, B::taxClass(['taxed' => true, 'advisedBy' => 'The accountant']), $from, 'POST', '/admin/taxes/classes/goods',
            ['etag' => '"rTestTag"', 'name' => 'Goods', 'taxed' => '1', 'advisedBy' => 'The accountant'], 'setTaxClass', ['taxClassKey' => 'goods']);

        $again->assertRedirect('http://localhost/admin/taxes');
        $this->assertSame(['name' => 'Goods', 'taxed' => true, 'advisedBy' => 'The accountant'], $this->api->callsTo('PUT', '/api/v1/taxClasses/goods')[1]['body']);
        $this->assertSame('Tax class saved', session('admin.done'));
    }

    public function test_a_class_switched_on_with_no_rate_is_refused_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/taxTable', 200, B::taxTable());
        $this->api->fallback('GET', '/api/v1/taxClasses', 200, B::taxClasses());
        $this->api->respond('PUT', '/api/v1/taxClasses/goods', 422, A::refusal('taxRateNeeded', 'Add a rate to the class before switching it on.'));

        $this->assertBackWithRefusal($this->from('/admin/taxes/classes/goods/edit')->post('/admin/taxes/classes/goods', ['etag' => '"rTestTag"', 'name' => 'Goods', 'taxed' => '1', 'advisedBy' => 'The accountant']),
            '/admin/taxes/classes/goods/edit', 'Add a rate to the class before switching it on.');
    }

    public function test_a_rate_is_added_as_millionths_and_a_rate_that_is_no_percentage_sends_nothing(): void
    {
        $this->travelTo(new \DateTimeImmutable(M::DAY.'T12:00:00Z'));
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/taxTable', 200, B::taxTable());
        $this->api->fallback('GET', '/api/v1/taxClasses', 200, B::taxClasses());
        $this->api->respond('POST', '/api/v1/taxClasses/goods/taxes', 201, ['name' => 'County tax', 'rateMillionths' => 12500, 'startsOn' => '2030-02-01']);

        $form = $this->get('/admin/taxes/classes/goods/rates/new');
        self::assertAdminPage($form);
        $form->assertSee('Add a rate to Goods')->assertSee('value="'.M::DAY.'"', false);

        $this->post('/admin/taxes/classes/goods/rates', ['name' => 'County tax', 'rate' => 'about seven', 'startsOn' => '2030-02-01'])->assertRedirect('http://localhost/admin/taxes/classes/goods/rates/new');
        $this->get('/admin/taxes/classes/goods/rates/new')->assertSee('Enter a percentage from 0 to 100');
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/taxClasses/goods/taxes'));

        $this->post('/admin/taxes/classes/goods/rates', ['name' => 'County tax', 'rate' => '1.25%', 'startsOn' => '2030-02-01'])->assertRedirect('http://localhost/admin/taxes');
        $this->assertSame(['name' => 'County tax', 'rateMillionths' => 12500, 'startsOn' => '2030-02-01'], $this->api->callsTo('POST', '/api/v1/taxClasses/goods/taxes')[0]['body']);
        $this->assertNull(session('admin.done'));
    }

    public function test_a_type_of_line_is_put_in_a_class_and_in_none(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/taxTable', 200, B::taxTable());
        $this->api->fallback('GET', '/api/v1/taxClasses', 200, B::taxClasses());
        $path = '/api/v1/lineTypes/materialsFee/taxClass';
        $this->api->respond('PUT', $path, 200, B::taxTable());
        $this->api->respond('PUT', $path, 200, ['etag' => '"rf6113d39143f4dd3b7db343bb21110b4"', ...B::taxTable(), 'lineTypes' => [['lineType' => 'membershipTerm', 'taxClassKey' => null], ['lineType' => 'materialsFee', 'taxClassKey' => null]]]);

        $form = $this->get('/admin/taxes/line-types/materialsFee/edit');
        self::assertAdminPage($form);
        $form->assertSee('Tax class of materials fee')->assertSee('<option value="goods" selected>', false);

        $this->post('/admin/taxes/line-types/materialsFee', ['etag' => '"rTestTag"', 'taxClassKey' => 'goods', 'advisedBy' => 'The accountant'])->assertRedirect('http://localhost/admin/taxes');
        $this->post('/admin/taxes/line-types/materialsFee', ['etag' => '"rTestTag"', 'taxClassKey' => ''])->assertRedirect('http://localhost/admin/taxes');

        $calls = $this->api->callsTo('PUT', $path);
        $this->assertSame(['taxClassKey' => 'goods', 'advisedBy' => 'The accountant'], $calls[0]['body']);
        $this->assertSame(['taxClassKey' => null], $calls[1]['body']);
        $this->assertSame('Tax class set', session('admin.done'));
        $this->get('/admin/taxes/line-types/noSuchType/edit')->assertStatus(404);
    }

    public function test_a_service_is_set_apart_in_a_class(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/taxTable', 200, B::taxTable());
        $this->api->fallback('GET', '/api/v1/taxClasses', 200, B::taxClasses());
        $this->api->fallback('GET', '/api/v1/items/'.A::id('item'), 200, B::item());
        $this->api->respond('PUT', '/api/v1/items/'.A::id('item').'/taxClass', 200, B::item('goods'));

        $form = $this->get('/admin/taxes/items/'.A::id('item').'/edit');
        self::assertAdminPage($form);
        $form->assertSee('Tax class of Sample Cubby')->assertSee('<option value="" selected>As recurring items</option>', false);

        $this->post('/admin/taxes/items/'.A::id('item'), ['etag' => '"rTestTag"', 'taxClassKey' => 'goods', 'advisedBy' => 'The accountant'])->assertRedirect('http://localhost/admin/taxes');
        $this->assertSame(['taxClassKey' => 'goods', 'advisedBy' => 'The accountant'], $this->api->callsTo('PUT', '/api/v1/items/'.A::id('item').'/taxClass')[0]['body']);
        $this->assertSame('Tax class set', session('admin.done'));
    }
}
