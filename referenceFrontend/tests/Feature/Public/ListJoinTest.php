<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\ApiClient\ApiTransport;
use App\Http\Controllers\Public\Lists\JoinCard;
use App\Http\Controllers\Public\Lists\RequestListSubscription;
use App\Http\Controllers\Public\Lists\ShowListJoin;
use App\Http\Controllers\Public\ShowHome;
use App\Http\Middleware\RespondToModal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * A visitor joins a mailing list from the public pages (docs/design.md MSG-3, SEC-14, SEC-16), with the
 * API scripted and nobody signed in: the card on the visitor's home with one list open to the public,
 * with several and with none, and none where the read is refused; the page of its own, choosing a list
 * by its address and saying so where there is none; Subscribe, which sends the address and the form's
 * key and draws only "Check your email.", in place and with script off; each refusal drawn under the field
 * with what was typed put back in the form alone; the key kept for a press whose outcome is not known;
 * and a person signed in still sent to the member's home.
 */
final class ListJoinTest extends TestCase
{
    private const string LISTS = '/api/v1/mailingLists';

    private const string ADDRESS = 'visitor@example.test';

    private ScriptedApi $api;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = (new ScriptedApi)
            ->always('GET', '/api/v1/organization', 200, A::organization())
            ->always('GET', '/api/v1/eventCategories', 200, A::list([]))
            ->always('GET', '/api/v1/announcements', 200, A::list([]))
            ->always('GET', '/api/v1/events', 200, A::list([]))
            ->always('GET', '/api/v1/areaBusyTimes', 200, A::list([]));
        $this->app->instance(ApiTransport::class, $this->api);
    }

    /**
     * A list open to the public, as listMailingLists answers it to a visitor.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its name.
     * @param  string  $description  What it is for.
     * @return array<string, string|bool>
     */
    private static function publicList(string $word, string $name, string $description = ''): array
    {
        return ['id' => A::id($word), 'etag' => '"rb380a751d29ad467b2be4b3f8e1004fe"', 'name' => $name, 'description' => $description, 'takesSignUps' => true];
    }

    /** Two lists open to the public. */
    private function twoLists(): void
    {
        $this->api->always('GET', self::LISTS, 200, A::list([self::publicList('news', 'Sample news', 'Once a month.'), self::publicList('classes', 'Sample classes', 'When classes are posted.')]));
    }

    /**
     * The path of the sign-up of a list.
     *
     * @param  string  $word  The list's id's word.
     */
    private static function signUps(string $word): string
    {
        return '/api/v1/mailingLists/'.A::id($word).'/subscribe';
    }

    /**
     * The idempotency key the card's form carries.
     *
     * @param  string  $html  The page.
     */
    private static function keyIn(string $html): string
    {
        self::assertSame(1, preg_match('#name="idempotencyKey" value="([0-9a-f]{32})"#', $html, $found), 'The form carries a key.');

        return $found[1] ?? '';
    }

    public function test_with_one_public_list_the_home_draws_its_card_under_the_members_card_and_stays_kept_a_minute(): void
    {
        $this->api->always('GET', self::LISTS, 200, A::list([self::publicList('news', 'Sample news', 'One email when classes are posted.')]));

        $page = $this->get('/')->assertOk()->assertHeader('Cache-Control', ShowHome::CACHE_CONTROL.'');
        $html = (string) $page->getContent();

        $card = InPlace::part($html, JoinCard::PART);
        $this->assertStringContainsString('id="listJoinTitle">Sample news</h3>', $card);
        $this->assertStringContainsString('One email when classes are posted.', $card);
        $this->assertStringContainsString('Email address', $card);
        $this->assertStringContainsString('>Subscribe</button>', $card);
        $this->assertStringContainsString('name="list" value="'.A::id('news').'"', $card);
        $this->assertStringContainsString('data-mh-target="'.JoinCard::PART.'"', $card);
        $this->assertStringNotContainsString('type="radio"', $card);
        $this->assertLessThan(strpos($html, 'id="'.JoinCard::PART.'"'), strpos($html, 'data-testid="membersCard"'), 'It stands under "Members pay less".');
    }

    public function test_with_several_public_lists_the_card_offers_a_choice_with_none_chosen(): void
    {
        $this->twoLists();

        $card = InPlace::part((string) $this->get('/')->assertOk()->getContent(), JoinCard::PART);

        $this->assertStringContainsString('id="listJoinTitle">'.JoinCard::SEVERAL.'</h3>', $card);
        $this->assertStringContainsString('<legend class="form-label">List</legend>', $card);
        $this->assertSame(2, substr_count($card, 'type="radio"'));
        $this->assertStringContainsString('When classes are posted.', $card);
        $this->assertStringNotContainsString('checked', $card);
        $read = $this->api->callsTo('GET', self::LISTS);
        $this->assertCount(1, $read, 'The lists are read in one call.');
        $this->assertSame('true', $read[0]['query']['takesSignUps'] ?? null, 'The one list keeps the lists that take a sign-up.');
    }

    public function test_with_no_public_list_or_a_read_refused_the_home_draws_no_card_and_the_rest_as_it_is(): void
    {
        $this->api->always('GET', self::LISTS, 200, A::list([]));
        $this->get('/')->assertOk()->assertDontSee('data-testid="listJoinCard"', false)->assertSee('data-testid="membersCard"', false);

        $this->api->always('GET', self::LISTS, 503, A::refusal('unavailable', 'Later.'));
        $this->get('/')->assertOk()->assertDontSee('data-testid="listJoinCard"', false)->assertDontSee('Later.')
            ->assertSee('data-testid="membersCard"', false)->assertSee('data-testid="calendar"', false);
    }

    public function test_the_page_of_its_own_chooses_the_list_its_address_names_and_says_where_there_is_none(): void
    {
        $this->twoLists();

        $page = $this->get('/lists/join?list='.A::id('classes'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $page->assertSee('<title>'.ShowListJoin::TITLE, false);
        $this->assertMatchesRegularExpression('#value="'.A::id('classes').'"\s+checked#', InPlace::part((string) $page->getContent(), JoinCard::PART));
        $this->assertDoesNotMatchRegularExpression('#value="'.A::id('news').'"\s+checked#', (string) $page->getContent());

        $this->api->always('GET', self::LISTS, 200, A::list([]));
        $this->asANewRequest();
        $this->get('/lists/join')->assertOk()->assertSeeText(ShowListJoin::NONE)->assertDontSee('data-testid="listJoinCard"', false);
    }

    public function test_subscribe_with_script_off_sends_the_address_under_the_forms_key_and_the_home_then_says_only_check_your_email(): void
    {
        $this->api->always('GET', self::LISTS, 200, A::list([self::publicList('news', 'Sample news')]));
        $key = self::keyIn((string) $this->get('/')->getContent());
        $this->api->respond('POST', self::signUps('news'), 202, ['mailingListId' => A::id('news')]);

        $this->post('/lists/join', ['idempotencyKey' => $key, 'from' => JoinCard::FROM_HOME, 'list' => A::id('news'), 'address' => ' '.self::ADDRESS])
            ->assertStatus(303)->assertRedirect(route('public.home'));

        $sent = $this->api->callsTo('POST', self::signUps('news'));
        $this->assertCount(1, $sent);
        $this->assertSame(['address' => self::ADDRESS], $sent[0]['body']);
        $this->assertSame($key, $sent[0]['headers']['Idempotency-Key']);
        $html = (string) $this->get('/')->assertOk()->getContent();
        $card = InPlace::part($html, JoinCard::PART);
        $this->assertStringContainsString(JoinCard::SENT, $card);
        $this->assertStringNotContainsString('<form', $card, 'Nothing else.');
        $this->assertStringNotContainsString(self::ADDRESS, $html, 'Nothing typed is drawn back.');
    }

    public function test_subscribe_in_place_for_a_chosen_list_redraws_the_card_alone(): void
    {
        $this->twoLists();
        $this->api->respond('POST', self::signUps('classes'), 202, ['mailingListId' => A::id('classes')]);

        $this->call('POST', '/lists/join', ['idempotencyKey' => str_repeat('a', 32), 'from' => JoinCard::FROM_PAGE, 'list' => A::id('classes'), 'address' => self::ADDRESS], [], [], InPlace::pressed(JoinCard::PART, url('/lists/join')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, route('lists.join'));
        $html = (string) $this->get('/lists/join', InPlace::read(JoinCard::PART))->assertOk()->getContent();

        $this->assertCount(1, $this->api->callsTo('POST', self::signUps('classes')));
        $this->assertStringContainsString(JoinCard::SENT, InPlace::part($html, JoinCard::PART));
        $this->assertDoesNotMatchRegularExpression('#data-mh-notice[\s>]#', $html, 'The card says it, and no notice does.');
    }

    /**
     * @return array<string, array{int, string, string, array<string, string>}>
     */
    public static function refusals(): array
    {
        return [
            'a malformed address' => [400, 'invalidArgument', 'Enter a valid email address.', ['address' => 'Enter a valid email address.']],
            'a list not open' => [404, 'notFound', 'That mailing list was not found.', []],
            'too many asks' => [429, 'overLimit', 'Too many requests for this address. Try again in an hour.', []],
        ];
    }

    /**
     * @param  array<string, string>  $fields  The fields the refusal names.
     */
    #[DataProvider('refusals')]
    public function test_a_refusal_is_drawn_under_the_field_in_the_servers_words_with_the_address_kept_in_the_form_alone(int $status, string $code, string $message, array $fields): void
    {
        $this->api->always('GET', self::LISTS, 200, A::list([self::publicList('news', 'Sample news')]));
        $this->api->respond('POST', self::signUps('news'), $status, A::refusal($code, $message, $fields));

        $this->post('/lists/join', ['idempotencyKey' => str_repeat('b', 32), 'from' => JoinCard::FROM_HOME, 'list' => A::id('news'), 'address' => self::ADDRESS])->assertRedirect(route('public.home'));
        $html = (string) $this->get('/')->assertOk()->getContent();

        $card = InPlace::part($html, JoinCard::PART);
        $this->assertMatchesRegularExpression('#name="address"\s+value="'.preg_quote(self::ADDRESS, '#').'".*id="listJoinAddress-error">'.preg_quote($message, '#').'</div>#s', $card);
        $this->assertSame(1, substr_count($html, self::ADDRESS), 'What was typed is in the form it was typed in, and nowhere else.');
        $this->assertStringNotContainsString(JoinCard::SENT, $html);
    }

    public function test_with_several_lists_and_none_chosen_nothing_is_sent_and_the_card_asks_for_one(): void
    {
        $this->twoLists();

        $this->post('/lists/join', ['idempotencyKey' => str_repeat('c', 32), 'from' => JoinCard::FROM_PAGE, 'address' => self::ADDRESS])->assertRedirect(route('lists.join'));

        $this->assertSame([], $this->api->callsTo('POST', self::signUps('news')));
        $this->assertSame([], $this->api->callsTo('POST', self::signUps('classes')));
        $card = InPlace::part((string) $this->get('/lists/join')->getContent(), JoinCard::PART);
        $this->assertStringContainsString(RequestListSubscription::CHOOSE, $card);
        $this->assertStringContainsString('value="'.self::ADDRESS.'"', $card);
    }

    public function test_the_form_carries_the_same_key_after_an_answer_not_known_and_a_new_one_once_answered(): void
    {
        $this->api->always('GET', self::LISTS, 200, A::list([self::publicList('news', 'Sample news')]));
        $key = self::keyIn((string) $this->get('/')->getContent());
        $this->api->respond('POST', self::signUps('news'), 503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.'));
        $this->api->respond('POST', self::signUps('news'), 429, A::refusal('overLimit', 'Too many requests for this address. Try again in an hour.'));
        $form = ['idempotencyKey' => $key, 'from' => JoinCard::FROM_HOME, 'list' => A::id('news'), 'address' => self::ADDRESS];

        $this->post('/lists/join', $form);
        $this->assertSame($key, self::keyIn((string) $this->get('/')->getContent()), 'Pressing again repeats that sending.');

        $this->post('/lists/join', $form);
        $this->assertNotSame($key, self::keyIn((string) $this->get('/')->getContent()));
    }

    public function test_a_person_signed_in_who_opens_the_home_still_goes_to_the_members_home(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);

        $this->get('/')->assertStatus(303)->assertRedirect('http://localhost/portal');
        $this->assertSame([], $this->api->callsTo('GET', self::LISTS));
    }
}
