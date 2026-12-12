<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CourseAnswers;
use Tests\Support\ItemAnswers as S;

/**
 * The Store kept to the items an event lists (docs/design.md EVT-45, SVC-13, W-135), with the client faked:
 * the address names the event, the list is asked kept to it, an item the whole Store does not show is drawn
 * there, the page names the class, and a link goes back to the whole Store, which leaves that item out. Kept to
 * a course alike, the list is asked kept to the course and the page names it.
 */
final class StoreItemsWithClassTest extends PortalTestCase
{
    public function test_the_store_kept_to_an_event_draws_its_items_names_the_class_and_leads_back_to_the_whole_store(): void
    {
        $this->signInAsMember();
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $items = [S::item('blades', 'Spare blades', ['shownInStore' => false]), S::item('glasses', 'Safety glasses')];
        $this->api->respond('GET', '/api/v1/items', 200, A::list($items));
        $this->api->respond('GET', '/api/v1/events/'.A::id('saw'), 200, C::event('saw', 'Track saw basics', $starts));

        $page = $this->get('/portal/store?eventId='.A::id('saw'))->assertOk();

        $page->assertSeeInOrder(['These items go with Track saw basics.', 'href="'.url('/portal/store').'"', 'All of the Store', 'Spare blades', 'Safety glasses'], false);
        $this->assertSame(A::id('saw'), $this->api->callsTo('GET', '/api/v1/items')[0]['query']['eventId']);
        $this->assertStringNotContainsString('data-testid="recurring"', (string) $page->getContent());

        $this->api->respond('GET', '/api/v1/items', 200, A::list($items));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/recurringItems', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/itemWaitlistEntries', 200, A::list([]));
        $whole = $this->get('/portal/store')->assertOk();
        $whole->assertDontSee('Spare blades');
        $whole->assertSee('Safety glasses');
        $whole->assertDontSee('data-testid="storeKeptTo"', false);
    }

    public function test_the_store_kept_to_a_course_asks_for_its_items_and_names_the_course(): void
    {
        $this->signInAsMember();
        $items = [S::item('blades', 'Spare blades', ['shownInStore' => false])];
        $this->api->respond('GET', '/api/v1/items', 200, A::list($items));
        $this->api->respond('GET', '/api/v1/courses/'.A::id('lathe'), 200, CourseAnswers::course('lathe', ['name' => 'Lathe basics']));

        $page = $this->get('/portal/store?courseId='.A::id('lathe'))->assertOk();

        $page->assertSeeInOrder(['These items go with Lathe basics.', 'All of the Store', 'Spare blades'], false);
        $query = $this->api->callsTo('GET', '/api/v1/items')[0]['query'];
        $this->assertSame(A::id('lathe'), $query['courseId']);
        $this->assertArrayNotHasKey('eventId', $query);
        $this->assertStringNotContainsString('data-testid="recurring"', (string) $page->getContent());
    }
}
