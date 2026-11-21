<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\BillingAnswers as B;

/**
 * The tax class of a general event's seat and of its materials fee on the form that changes the event
 * (docs/design.md PAY-67, setEventTaxClass): drawn only while a class of the tax table is taxed, disabled
 * for a person who may not set it, chosen as the event has it, set before the other changes only where the
 * class chosen is not the one drawn, with the tag the form was drawn with and the advice, and refused beside
 * its field in the server's words. A class asks none: its lines are its course's.
 */
final class EventTaxClassFormsTest extends EventsScreenTestCase
{
    /** The event's tag as the change form reads it. */
    private const string READ_TAG = '"r651ecfa386656a77dbb83b11590b8f72"';

    /** The event's tag as changeEvent answers it, once changed. */
    private const string CHANGED_TAG = '"r0b1c2d3e4f5061728394a5b6c7d8e9f0"';

    /** The values the change form of the general event below is drawn with. */
    private const array DRAWN = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => 'none',
        'private' => '0', 'registration' => 'here', 'seats' => '6', 'guestLimit' => '0', 'prices' => ['member' => '20.00', 'nonmember' => '35.00', 'materialsFee' => ''],
        'waiverAsked' => '1', 'note' => '', 'taxClasses' => ['classSeat' => '', 'materialsFee' => 'supplies']];

    /**
     * A general event whose materials fee is set apart in Supplies, as readEvent answers it.
     *
     * @param  array<string, mixed>  $managed  Fields of the managed answer over these.
     * @return array<string, mixed>
     */
    private static function general(array $managed = []): array
    {
        return self::managed(['taxClasses' => [['lineType' => 'materialsFee', 'taxClassKey' => 'supplies']], ...$managed],
            ['type' => 'generalEvent', 'course' => null, 'title' => 'Open evening']);
    }

    /**
     * The tax table with Goods, not taxed, and Supplies, taxed; or with Goods alone, not taxed.
     *
     * @param  bool  $taxed  Whether a class of it is taxed.
     * @return array<string, mixed>
     */
    private static function table(bool $taxed = true): array
    {
        return ['etag' => '"r73e8661eea2183031dfa7df421bf88ec"', 'classes' => $taxed ? [B::taxClass(), B::taxClass(['key' => 'supplies', 'name' => 'Supplies', 'taxed' => true])] : [B::taxClass()], 'lineTypes' => []];
    }

    /**
     * The change form as the browser sends it, drawn from the general event.
     *
     * @param  array<string, mixed>  $typed  Fields typed over the values drawn.
     * @return array<string, mixed>
     */
    private static function changeForm(array $typed = []): array
    {
        return [...self::DRAWN, 'categoryIds' => [self::CATEGORY], 'drawn' => self::DRAWN, 'etag' => self::READ_TAG, ...$typed];
    }

    public function test_the_fields_are_drawn_after_the_materials_fee_with_a_taxed_class_and_chosen_as_the_event_has_them(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::MoneyTaxTableManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->answer('GET', '/api/v1/taxTable', 200, self::table());

        $page = $this->get('/admin/events/'.self::EVENT.'/edit')->assertOk();

        $page->assertSeeInOrder(['A materials fee', 'Tax class of the seat', 'As class seats', 'Goods (not taxed)', 'Supplies',
            'Tax class of the materials fee', 'As materials fees', 'Goods (not taxed)', 'Supplies', 'Advised by', 'Seats']);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('/name="taxClasses\[classSeat\]"[^>]*>\s*<option value="" selected>As class seats/', $html);
        $this->assertMatchesRegularExpression('/name="taxClasses\[materialsFee\]".*?<option value="supplies" selected>Supplies</s', $html);
        $this->assertStringContainsString('name="etag" value="'.e(self::READ_TAG).'"', $html, 'The form carries the event\'s tag as it was read.');
        $this->assertDoesNotMatchRegularExpression('/<select [^>]*name="taxClasses\[classSeat\]"[^>]*disabled/', $html);
    }

    public function test_while_no_class_is_taxed_the_form_draws_no_tax_field(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::MoneyTaxTableManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->answer('GET', '/api/v1/taxTable', 200, self::table(false));

        $page = $this->get('/admin/events/'.self::EVENT.'/edit')->assertOk();

        $page->assertSee('A materials fee')->assertDontSee('Tax class of the seat')->assertDontSee('name="advisedBy"', false)->assertDontSee('data-testid="eventTaxClassFields"', false);
    }

    public function test_a_person_who_may_not_set_the_classes_is_drawn_them_disabled_with_the_kits_words(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->answer('GET', '/api/v1/taxTable', 200, self::table());

        $html = (string) $this->get('/admin/events/'.self::EVENT.'/edit')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<select [^>]*name="taxClasses\[classSeat\]"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/<select [^>]*name="taxClasses\[materialsFee\]"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/<input [^>]*name="advisedBy"[^>]*disabled/', $html);
        $this->assertStringContainsString(NoPermission::WORDS, $html);
    }

    public function test_the_tables_refusal_is_drawn_in_the_fields_place(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::MoneyTaxTableManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->answer('GET', '/api/v1/taxTable', 503, self::refused('unavailable', 'The tax table could not be read. Try again in a minute.'));

        $this->get('/admin/events/'.self::EVENT.'/edit')->assertOk()->assertSee('The tax table could not be read. Try again in a minute.')->assertDontSee('Tax class of the seat');
    }

    public function test_a_classs_form_and_the_form_that_makes_an_event_draw_no_tax_field_and_read_no_table(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::MoneyTaxTableManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $this->get('/admin/events/'.self::EVENT.'/edit')->assertOk()->assertDontSee('Tax class of the seat')->assertDontSee('name="taxClasses', false);
        $this->get('/admin/events/new')->assertOk()->assertSee('A materials fee')->assertDontSee('Tax class of the seat');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/taxTable'));
    }

    public function test_a_save_that_changes_one_line_sets_that_one_first_with_the_tag_the_form_was_drawn_with_and_the_advice(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::MoneyTaxTableManage);
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::CHANGED_TAG]));
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 204, null);

        $this->patch('/admin/events/'.self::EVENT, self::changeForm(['note' => 'Bring shoes.', 'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'supplies'], 'advisedBy' => 'The accountant']))
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'The event was changed.');

        $calls = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass');
        $this->assertCount(1, $calls);
        $this->assertSame(['taxClassKey' => 'supplies', 'advisedBy' => 'The accountant'], $calls[0]['body']);
        $this->assertSame(self::READ_TAG, $calls[0]['headers']['If-Match'], 'The tag is the one the form was drawn with, sent before anything else is saved.');
        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT));
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass'));
    }

    public function test_a_class_changed_alone_goes_with_the_tag_the_form_was_drawn_with_and_a_second_line_with_the_tag_read_again(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::MoneyTaxTableManage);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 204, null);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::CHANGED_TAG]));
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass', 204, null);

        $this->patch('/admin/events/'.self::EVENT, self::changeForm(['taxClasses' => ['classSeat' => 'goods', 'materialsFee' => '']]))
            ->assertSessionHas('admin.done', 'The event was changed.');

        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT));
        $seat = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass');
        $fee = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass');
        $this->assertSame(self::READ_TAG, $seat[0]['headers']['If-Match']);
        $this->assertSame(['taxClassKey' => null], $fee[0]['body']);
        $this->assertSame(self::CHANGED_TAG, $fee[0]['headers']['If-Match']);
    }

    public function test_a_save_that_changes_no_class_sends_none(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::MoneyTaxTableManage);
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, self::general());

        $this->patch('/admin/events/'.self::EVENT, self::changeForm(['note' => 'Bring shoes.', 'advisedBy' => 'The accountant']))->assertSessionHas('admin.done', 'The event was changed.');
        $this->patch('/admin/events/'.self::EVENT, self::changeForm())->assertSessionHas('admin.done', 'Nothing was changed.');

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass'));
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass'));
    }

    public function test_a_refused_class_is_drawn_beside_its_field_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::MoneyTaxTableManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::table());
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 400,
            self::refused('malformed', 'Say who advised a taxed class.', ['taxClassKey' => 'Supplies is taxed: say who advised it.']));

        $this->patch('/admin/events/'.self::EVENT, self::changeForm(['taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'supplies']]))->assertRedirect('/admin/events/'.self::EVENT.'/edit');

        $html = (string) $this->get('/admin/events/'.self::EVENT.'/edit')->assertSee('Say who advised a taxed class.')->assertSee('Supplies is taxed: say who advised it.')->getContent();
        $this->assertMatchesRegularExpression('/<select class="[^"]*is-invalid[^"]*" id="eventFacts-taxClasses-classSeat".*?<option value="supplies" selected>Supplies</s', $html, 'The refusal is beside the seat\'s field, with the class chosen put back.');
        $this->assertDoesNotMatchRegularExpression('/is-invalid[^"]*" id="eventFacts-taxClasses-materialsFee"/', $html);
    }

    public function test_a_save_over_a_version_changed_since_keeps_the_tag_it_sent(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::MoneyTaxTableManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::CHANGED_TAG]));
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::table());
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 412, self::refused('changedSinceRead', 'Someone changed this event since you opened it. Open it again, then save.'));

        $this->patch('/admin/events/'.self::EVENT, self::changeForm(['taxClasses' => ['classSeat' => 'goods', 'materialsFee' => 'supplies']]))->assertRedirect('/admin/events/'.self::EVENT.'/edit');

        $html = (string) $this->get('/admin/events/'.self::EVENT.'/edit')->assertSee('Someone changed this event since you opened it.')->getContent();
        $this->assertStringContainsString('name="etag" value="'.e(self::READ_TAG).'"', $html);
    }

    public function test_the_reauthentication_is_asked_over_the_form_and_its_answer_sends_the_form_again(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::MoneyTaxTableManage);
        $from = '/admin/events/'.self::EVENT.'/edit';
        $this->api->fallback('PATCH', '/api/v1/events/'.self::EVENT, 200, self::general());
        $typed = array_diff_key(self::changeForm(['taxClasses' => ['classSeat' => 'goods', 'materialsFee' => 'supplies']]), ['private' => true, 'registration' => true, 'seats' => true, 'guestLimit' => true, 'waiverAsked' => true, 'note' => true]);

        $again = $this->sendThroughReauthentication('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 204, null, $from, 'PATCH', '/admin/events/'.self::EVENT,
            $typed, 'setEventTaxClass', ['eventId' => self::EVENT, 'lineType' => 'classSeat']);

        $again->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'The event was changed.');
        $this->assertCount(2, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass'));
    }
}
