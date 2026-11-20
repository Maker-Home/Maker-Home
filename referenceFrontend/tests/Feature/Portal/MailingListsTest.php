<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\MailingLists\ShowMailingLists;
use App\Http\Middleware\AnswerModal;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * A member's mailing lists (docs/design.md MSG-3, MSG-5, POR-9), with the client faked: the page with
 * each list, whether they get it and one button that joins or leaves it, from one call; a list the old
 * member system keeps offers no button; with no address known to be theirs no list is shown; and the
 * press, in place, with its refusal in the server's words inside the card.
 */
final class MailingListsTest extends PortalTestCase
{
    /**
     * The member's lists at the API.
     */
    private function lists(): string
    {
        return '/api/v1/people/'.$this->personId.'/listSubscriptions';
    }

    /**
     * One list as its owner sees it.
     *
     * @param  string  $word  A word its id is made from.
     * @param  string  $name  Its name.
     * @param  bool  $subscribed  Whether the address gets it.
     * @param  bool  $changeable  Whether it may be changed here.
     * @return array<string, mixed>
     */
    public static function option(string $word, string $name, bool $subscribed, bool $changeable = true): array
    {
        return ['mailingListId' => A::id($word), 'name' => $name, 'description' => 'Sample description of '.$name, 'type' => 'subscribed',
            'subscribed' => $subscribed, 'changeable' => $changeable];
    }

    public function test_the_page_shows_each_list_with_join_or_leave_from_one_call(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->lists(), 200, ['etag' => '"r37507e93f681f608cf3b401173701ab4"', 'addressKnown' => true, 'unsubscribedFromEveryList' => false, 'lists' => [
            self::option('news', 'Sample news', true),
            self::option('classes', 'Sample classes', false),
            self::option('imported', 'Sample imported list', true, false),
        ]]);

        $page = $this->get('/portal/lists');

        self::assertPortalPage($page);
        self::assertAccountMenuOffers($page, 'Mailing lists');
        $page->assertSeeText('Sample news')->assertSeeText('Sample classes')->assertSeeText('Still kept in the old member system');
        $html = (string) $page->getContent();
        $this->assertSame(2, substr_count($html, 'data-testid="mailingListForm"'), 'The list the old member system keeps has no button.');
        $this->assertStringContainsString('action="'.url('/portal/lists/'.A::id('classes')).'"', $html);
        $this->assertMatchesRegularExpression('#name="subscribed" value="1">\s*<button[^>]*>Join#', $html);
        $this->assertMatchesRegularExpression('#name="subscribed" value="0">\s*<button[^>]*>Leave#', $html);
        $this->assertCount(1, $this->api->callsTo('GET', $this->lists()));
    }

    public function test_with_no_address_known_to_be_theirs_no_list_is_shown(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->lists(), 200, ['etag' => '"r2361cc484da1c8059e22da485caf22b9"', 'addressKnown' => false, 'unsubscribedFromEveryList' => false, 'lists' => []]);

        $this->get('/portal/lists')->assertOk()->assertSee('data-testid="listsNoAddress"', false)->assertDontSee('data-testid="mailingList"', false);
    }

    public function test_joining_a_list_sends_the_choice_and_says_so(): void
    {
        $this->signInAsMember();
        $this->api->answer('PUT', $this->lists().'/'.A::id('classes'), 200, self::option('classes', 'Sample classes', true));

        $this->put('/portal/lists/'.A::id('classes'), ['subscribed' => '1'])->assertStatus(303)->assertRedirect('/portal/lists');

        $this->assertSame(['subscribed' => true], $this->api->callsTo('PUT', $this->lists().'/'.A::id('classes'))[0]['body']);
        $this->api->answer('GET', $this->lists(), 200, ['etag' => '"r37507e93f681f608cf3b401173701ab4"', 'addressKnown' => true, 'unsubscribedFromEveryList' => false, 'lists' => []]);
        $this->get('/portal/lists')->assertSeeText('You joined Sample classes.');
    }

    public function test_join_acts_in_place_redrawing_the_card_of_lists_and_saying_so(): void
    {
        $this->signInAsMember();
        $this->api->answer('PUT', $this->lists().'/'.A::id('classes'), 200, self::option('classes', 'Sample classes', true));

        $this->call('PUT', '/portal/lists/'.A::id('classes'), ['subscribed' => '1'], [], [], InPlace::pressed(ShowMailingLists::LISTS, url('/portal/lists')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/lists'));
        $this->api->answer('GET', $this->lists(), 200, ['etag' => '"r37507e93f681f608cf3b401173701ab4"', 'addressKnown' => true, 'unsubscribedFromEveryList' => false, 'lists' => [self::option('classes', 'Sample classes', true)]]);
        $html = (string) $this->get('/portal/lists', InPlace::read(ShowMailingLists::LISTS))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="mailingListSubscribed"[^>]*>Yes</td>.*?name="subscribed" value="0">\s*<button[^>]*>Leave#s', InPlace::part($html, ShowMailingLists::LISTS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">You joined Sample classes.</div>', $html);
    }

    public function test_leaving_a_list_refused_shows_the_servers_words(): void
    {
        $this->signInAsMember();
        $this->api->answer('PUT', $this->lists().'/'.A::id('imported'), 422, A::refusal('inChargeElsewhere', 'This list is kept in the old member system for now.'));

        $this->call('PUT', '/portal/lists/'.A::id('imported'), ['subscribed' => '0'], [], [], InPlace::pressed(ShowMailingLists::LISTS, url('/portal/lists')))->assertRedirect('/portal/lists');

        $this->assertSame(['subscribed' => false], $this->api->callsTo('PUT', $this->lists().'/'.A::id('imported'))[0]['body']);
        $this->api->answer('GET', $this->lists(), 200, ['etag' => '"r37507e93f681f608cf3b401173701ab4"', 'addressKnown' => true, 'unsubscribedFromEveryList' => true, 'lists' => [self::option('imported', 'Sample imported list', true, false)]]);
        $html = (string) $this->get('/portal/lists', InPlace::read(ShowMailingLists::LISTS))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-testid="mailingListRefused">.*?This list is kept in the old member system for now\..*?You left every list\.#s', InPlace::part($html, ShowMailingLists::LISTS));
    }
}
