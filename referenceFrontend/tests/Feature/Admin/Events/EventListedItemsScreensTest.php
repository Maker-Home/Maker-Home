<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ItemAnswers;

/**
 * The Store items a general event lists, on its Edit (docs/design.md EVT-45): a line of pills of those it
 * lists in their order, and the save sends a changed list in the event's one change.
 */
final class EventListedItemsScreensTest extends EventsScreenTestCase
{
    public function test_a_general_events_edit_draws_its_store_items_and_the_save_sends_a_changed_list(): void
    {
        $this->holding(PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventAreaView, PermissionKey::MembersItemCreate, PermissionKey::MembersItemEdit);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed([], ['type' => 'generalEvent', 'course' => null, 'itemIds' => [A::id('kit')]]));
        $this->api->respond('GET', '/api/v1/items', 200, A::list([ItemAnswers::item('kit', 'Starter kit'), ItemAnswers::item('blades', 'Spare blades', ['shownInStore' => false])]));

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="listedItemsField".*name="itemIds\[\]" value="'.A::id('kit').'".*data-mh-pill-name>Starter kit</span>#s', $html);
        $this->assertStringNotContainsString('data-mh-pill-name>Spare blades', $html, 'An item it does not list is no pill.');
        $this->assertStringContainsString('name="itemIdsListed" value="'.A::id('kit').'"', $html);

        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, self::managed([], ['type' => 'generalEvent', 'course' => null]));
        $drawn = ['title' => 'Safety class one', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => 'none',
            'private' => '0', 'registration' => 'none', 'agreementsAsked' => '1', 'note' => ''];
        $this->patch('/admin/events/'.self::EVENT, [...$drawn, 'categoryIds' => [self::CATEGORY], 'type' => '', 'drawn' => $drawn, 'etag' => self::EVENT_TAG,
            'itemIdsDrawn' => '1', 'itemIdsListed' => A::id('kit'), 'itemIds' => [A::id('kit'), A::id('blades')]]);

        $this->assertSame(['itemIds' => [A::id('kit'), A::id('blades')]], $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[0]['body']);
    }

    public function test_store_items_posted_by_a_person_who_may_not_choose_them_are_answered_as_their_disabled_group_and_nothing_is_sent(): void
    {
        $this->holding(PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventAreaView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed([], ['type' => 'generalEvent', 'course' => null, 'itemIds' => [A::id('kit')]]));
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, self::managed([], ['type' => 'generalEvent', 'course' => null]));
        $drawn = ['title' => 'Safety class one', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => 'none',
            'private' => '0', 'registration' => 'none', 'agreementsAsked' => '1', 'note' => ''];

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $this->patch('/admin/events/'.self::EVENT, [...$drawn, 'categoryIds' => [self::CATEGORY], 'type' => '', 'drawn' => $drawn, 'etag' => self::EVENT_TAG, 'note' => 'Bring gloves.',
            'itemIdsDrawn' => '1', 'itemIdsListed' => A::id('kit'), 'itemIds' => [A::id('kit'), A::id('blades')]])->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertStringContainsString('data-testid="itemsCard"', $html, 'The card is drawn, its group disabled.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'Nothing of the save is sent, so no part of it is left out without a word.');
    }
}
