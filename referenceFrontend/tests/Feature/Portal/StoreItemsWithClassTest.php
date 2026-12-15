<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ItemAnswers as S;
use Tests\Support\ProgramAnswers;

/**
 * The Store kept to the items a program lists for every session of it (docs/design.md EVT-45, SVC-13, W-135),
 * with the client faked: the address names the program, the list is asked kept to it, an item the whole Store
 * does not show is drawn there, the page names the program, and a link goes back to the whole Store, which
 * leaves that item out.
 */
final class StoreItemsWithClassTest extends PortalTestCase
{
    public function test_the_store_kept_to_a_program_draws_its_items_names_the_program_and_leads_back_to_the_whole_store(): void
    {
        $this->signInAsMember();
        $items = [S::item('blades', 'Spare blades', ['shownInStore' => false]), S::item('glasses', 'Safety glasses')];
        $this->api->respond('GET', '/api/v1/items', 200, A::list($items));
        $this->api->respond('GET', '/api/v1/programs/'.A::id('saw'), 200, ProgramAnswers::program('saw', ['name' => 'Track saw basics']));

        $page = $this->get('/portal/store?programId='.A::id('saw'))->assertOk();

        $page->assertSeeInOrder(['These items go with Track saw basics.', 'href="'.url('/portal/store').'"', 'All of the Store', 'Spare blades', 'Safety glasses'], false);
        $this->assertSame(A::id('saw'), $this->api->callsTo('GET', '/api/v1/items')[0]['query']['programId']);
        $this->assertStringNotContainsString('data-testid="recurring"', (string) $page->getContent());

        $this->api->respond('GET', '/api/v1/items', 200, A::list($items));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/recurringItems', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/itemWaitlistEntries', 200, A::list([]));
        $whole = $this->get('/portal/store')->assertOk();
        $whole->assertDontSee('Spare blades');
        $whole->assertSee('Safety glasses');
        $whole->assertDontSee('data-testid="storeKeptTo"', false);
    }

    public function test_the_store_kept_to_a_program_asks_for_its_items_and_names_the_program(): void
    {
        $this->signInAsMember();
        $items = [S::item('blades', 'Spare blades', ['shownInStore' => false])];
        $this->api->respond('GET', '/api/v1/items', 200, A::list($items));
        $this->api->respond('GET', '/api/v1/programs/'.A::id('lathe'), 200, ProgramAnswers::program('lathe', ['name' => 'Lathe basics']));

        $page = $this->get('/portal/store?programId='.A::id('lathe'))->assertOk();

        $page->assertSeeInOrder(['These items go with Lathe basics.', 'All of the Store', 'Spare blades'], false);
        $query = $this->api->callsTo('GET', '/api/v1/items')[0]['query'];
        $this->assertSame(A::id('lathe'), $query['programId']);
        $this->assertArrayNotHasKey('sessionId', $query);
        $this->assertStringNotContainsString('data-testid="recurring"', (string) $page->getContent());
    }
}
