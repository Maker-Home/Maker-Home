<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\PersonAccessReader;
use App\Http\Controllers\Admin\People\ShowAssignAccessCard;
use App\Http\Middleware\AnswerModal;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;

/**
 * Assigning a card to a person and replacing one of theirs, from the Access cards card of the Access section of their page
 * (docs/design.md ACC-6, ACC-18), with the client faked. Assign card in the card's header and Replace on
 * each current card's row open the one form in a modal, and each is drawn disabled, with words that say
 * why, for an admin who may not assign cards. The form sends the number exactly as it was typed, the name
 * where one was typed, and the card it replaces; its save redraws the card in place. Each refusal is drawn
 * in the form in the server's words, beside the field it names. The number is never drawn again, and is
 * in no session, no log and no flashed field, after a refusal and after a success.
 */
final class AccessCardAssigningTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string ACCESS = 'http://localhost/admin/people/'.self::OTHER;

    private const string CARD = 'CardCardCardCardCard01';

    private const string OLD_CARD = 'CardCardCardCardCard02';

    private const string NEW_CARD = 'CardCardCardCardCard03';

    /** A card's number as a desk's card reader types it, with the zeros that lead it. */
    private const string NUMBER = '0000510001';

    /** The log, kept in memory. */
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    public function test_assign_card_and_replace_open_the_form_in_a_modal_that_redraws_the_card(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView, PermissionKey::AccessAccessCardCreate);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/accessCards', 200, self::page([self::accessCard(self::CARD, 'Blue fob'), self::accessCard(self::OLD_CARD, 'Lost fob', ['unassignedAt' => self::at('-1 day')])]));

        $card = InPlace::part((string) $this->get(self::ACCESS)->assertOk()->getContent(), PersonAccessReader::CARDS);

        $this->assertStringContainsString('href="http://localhost/admin/people/'.self::OTHER.'/accessCards/new" data-mh-modal="" data-mh-target="'.PersonAccessReader::CARDS.'" data-testid="assignAccessCard">Assign card</a>', $card);
        $this->assertStringContainsString('href="http://localhost/admin/people/'.self::OTHER.'/accessCards/'.self::CARD.'/replacement" data-mh-modal="" data-mh-target="'.PersonAccessReader::CARDS.'" data-testid="replaceAccessCard">Replace</a>', $card);
        $this->assertSame(1, substr_count($card, 'data-testid="replaceAccessCard"'), 'A card unassigned already is offered no Replace.');
    }

    public function test_assign_card_and_replace_are_drawn_disabled_with_words_for_an_admin_who_may_not_assign_cards(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/accessCards', 200, self::page([self::accessCard(self::CARD, 'Blue fob')]));

        $page = (string) $this->get(self::ACCESS)->assertOk()->getContent();

        $document = HTMLDocument::createFromString($page, LIBXML_NOERROR);
        foreach (['assignAccessCard', 'replaceAccessCard'] as $testid) {
            $control = $document->querySelector('[data-testid="'.$testid.'"]');
            $this->assertNotNull($control, $testid.' is drawn.');
            $this->assertSame('BUTTON', $control->tagName);
            $this->assertTrue($control->hasAttribute('disabled'), $testid.' is disabled.');
            $this->assertSame(ShowAssignAccessCard::NO_PERMISSION, $control->getAttribute('title'));
        }
        $this->assertSame("Your role doesn't assign cards.", ShowAssignAccessCard::NO_PERMISSION);
        $this->assertStringNotContainsString('/accessCards/new"', $page);
        $this->assertStringNotContainsString('/replacement"', $page);
    }

    public function test_the_form_takes_the_number_in_a_field_the_browser_keeps_nothing_of(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::AccessAccessCardCreate);

        $form = $this->get(self::PAGE.'/accessCards/new')->assertOk();

        $form->assertSee('Assign card')->assertSee('action="http://localhost/admin/people/'.self::OTHER.'/accessCards"', false);
        $html = (string) $form->getContent();
        $number = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="cardNumber"]');
        $this->assertNotNull($number);
        $this->assertSame('cardNumber', $number->getAttribute('name'));
        $this->assertSame('text', $number->getAttribute('type'));
        $this->assertSame('off', $number->getAttribute('autocomplete'));
        $this->assertTrue($number->hasAttribute('autofocus'));
        $this->assertSame('', $number->getAttribute('value'), 'The number\'s field is drawn with no value.');
        $form->assertSeeInOrder(['Card number', 'Scan the card, or type its number.', 'Name', 'Left empty, it is called Card.', '>Assign</button>'], false);
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/accessCards'), 'Assign reads nothing.');
    }

    public function test_assign_sends_the_number_as_typed_and_redraws_the_card_in_place(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView, PermissionKey::AccessAccessCardCreate);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('POST', self::PERSON.'/accessCards', 201, self::accessCard(self::NEW_CARD, 'Blue fob', ['assignedAt' => self::at('-1 second')]));
        $this->api->answer('POST', self::PERSON.'/accessCards', 201, self::accessCard(self::NEW_CARD, 'Card', ['assignedAt' => self::at('-1 second')]));
        $this->api->answer('GET', self::PERSON.'/accessCards', 200, self::page([self::accessCard(self::NEW_CARD, 'Blue fob')]));

        $this->call('POST', self::PAGE.'/accessCards', ['cardNumber' => self::NUMBER, 'name' => 'Blue fob'], [], [], InPlace::fromModal(self::ACCESS))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::ACCESS.'#access');
        $after = (string) $this->get(self::ACCESS, InPlace::read(PersonAccessReader::CARDS))->assertOk()->getContent();
        $this->from(self::ACCESS)->post(self::PAGE.'/accessCards', ['cardNumber' => 'ab12CD', 'name' => ''])->assertRedirect(self::ACCESS.'#access');

        $sent = $this->api->callsTo('POST', self::PERSON.'/accessCards');
        $this->assertTrue($sent[0]['body'] === ['number' => self::NUMBER, 'name' => 'Blue fob'], 'The number is sent with its zeros, as typed.');
        $this->assertTrue($sent[1]['body'] === ['number' => 'ab12CD'], 'Its letters keep their case, and a name left empty is not sent.');
        $this->assertStringContainsString('Blue fob', InPlace::part($after, PersonAccessReader::CARDS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Blue fob was assigned.</div>', $after);
        $this->assertNumberKeptNowhere(self::NUMBER, $after);
        $this->assertNumberKeptNowhere('ab12CD');
    }

    public function test_replace_is_titled_for_the_card_and_sends_the_card_it_replaces(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView, PermissionKey::AccessAccessCardCreate);
        $this->api->answer('GET', self::PERSON.'/accessCards', 200, self::page([self::accessCard(self::OLD_CARD, 'Lost fob', ['unassignedAt' => self::at('-1 day')])], 'nextPage'));
        $this->api->answer('GET', self::PERSON.'/accessCards', 200, self::page([self::accessCard(self::CARD, 'Blue fob')]));

        $form = $this->get(self::PAGE.'/accessCards/'.self::CARD.'/replacement')->assertOk();

        $form->assertSee('Replace Blue fob')->assertSee('The card it replaces stops working now.');
        $form->assertSee('action="http://localhost/admin/people/'.self::OTHER.'/accessCards/'.self::CARD.'/replacement"', false);
        $this->assertSame('nextPage', $this->api->callsTo('GET', self::PERSON.'/accessCards')[1]['query']['cursor'] ?? null, 'The cards are read to the end of their pages.');

        $this->api->answer('POST', self::PERSON.'/accessCards', 201, self::accessCard(self::NEW_CARD, 'Green fob'));
        $this->call('POST', self::PAGE.'/accessCards/'.self::CARD.'/replacement', ['cardNumber' => self::NUMBER, 'name' => 'Green fob'], [], [], InPlace::fromModal(self::ACCESS))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::ACCESS.'#access');

        $this->assertTrue($this->api->callsTo('POST', self::PERSON.'/accessCards')[0]['body'] === ['number' => self::NUMBER, 'name' => 'Green fob', 'replacementFor' => self::CARD], 'The card it replaces is sent with the number.');
        $this->assertSame('Green fob was assigned, and the card it replaces stopped working.', $this->doneSentence());
    }

    public function test_replace_for_a_card_that_is_not_a_current_one_says_so_and_offers_no_form(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView, PermissionKey::AccessAccessCardCreate);
        $this->api->answer('GET', self::PERSON.'/accessCards', 200, self::page([self::accessCard(self::CARD, 'Blue fob', ['unassignedAt' => self::at('-1 day')])]));

        $page = $this->get(self::PAGE.'/accessCards/'.self::CARD.'/replacement')->assertNotFound();

        $page->assertSee('There is no such card among their current cards.')->assertDontSee('data-testid="assignAccessCardForm"', false);
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string, 3: array<string, string>, 4: bool}>
     */
    public static function refusals(): array
    {
        return [
            'a card assigned already' => [409, 'accessCardTaken', 'This card is assigned already. Unassign it first, or use another card.', ['number' => 'This card is assigned already.'], false],
            'a child who never signed in' => [422, 'signInNotSetUp', 'This person has not set up their own way to sign in yet, so they are given no card.', [], false],
            'a number of the wrong shape' => [400, 'malformed', 'Some of what you entered is not right.', ['number' => 'Use letters and digits alone.'], false],
            'a card to replace that is none of theirs' => [422, 'unknownReference', 'That card to replace was not found.', ['replacementFor' => 'No card of this person has this id.'], true],
        ];
    }

    /**
     * @param  array<string, string>  $fields  The fields the refusal names.
     */
    #[DataProvider('refusals')]
    public function test_each_refusal_is_drawn_in_the_form_in_the_servers_words_and_the_number_is_not_drawn_again(int $status, string $code, string $message, array $fields, bool $replacing): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView, PermissionKey::AccessAccessCardCreate);
        $form = self::PAGE.'/accessCards'.($replacing ? '/'.self::CARD.'/replacement' : '');
        $formPage = 'http://localhost'.self::PAGE.'/accessCards/'.($replacing ? self::CARD.'/replacement' : 'new');
        $this->api->answer('POST', self::PERSON.'/accessCards', $status, self::refusal($code, $message, $fields));

        $this->call('POST', $form, ['cardNumber' => self::NUMBER, 'name' => 'Blue fob'], [], [], InPlace::fromModal(self::ACCESS))->assertRedirect($formPage);
        $this->assertSame('Blue fob', session('_old_input.name'), 'The name is flashed for the form drawn again.');
        $this->assertNumberKeptNowhere(self::NUMBER);
        if ($replacing) {
            $this->api->answer('GET', self::PERSON.'/accessCards', 200, self::page([self::accessCard(self::CARD, 'Old fob')]));
        }
        $drawn = $this->get($formPage, ['MH-Modal' => '1'])->assertOk();

        $drawn->assertSee('data-mh-modal-refusal', false)->assertSee($message);
        $html = (string) $drawn->getContent();
        if (isset($fields['number'])) {
            $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="assignAccessCard-number".*id="assignAccessCard-number-error">'.preg_quote($fields['number'], '#').'</div>#s', $html, 'The words for the number are drawn beside its field.');
        }
        $this->assertStringContainsString('value="Blue fob"', $html, 'The name comes back.');
        $this->assertNumberKeptNowhere(self::NUMBER, $html);
    }

    /**
     * Assert that a card's number is in no page drawn, no session entry, no field flashed and no log line.
     * Each is held as a yes or no, so that a failure's message never prints the number.
     *
     * @param  string  $number  The number.
     * @param  string  $page  A page drawn after it was sent.
     */
    private function assertNumberKeptNowhere(string $number, string $page = ''): void
    {
        $this->assertFalse(str_contains($page, $number), 'No page draws the number.');
        $this->assertFalse(str_contains(serialize($this->app['session.store']->all()), $number), 'The session holds no number, nor any field flashed.');
        $this->assertFalse(str_contains((string) json_encode($this->log->entries()), $number), 'No log line holds the number.');
    }

    /**
     * The sentence the last press left to be said, read from the page it goes back to.
     */
    private function doneSentence(): string
    {
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/accessCards', 200, self::page([]));
        preg_match('#data-mh-notice data-testid="done">([^<]*)</div>#', (string) $this->get(self::ACCESS)->getContent(), $done);

        return $done[1] ?? '';
    }

    /**
     * An access card as the API answers it, assigned a month ago by nobody named and current.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function accessCard(string $id, string $name, array $fields = []): array
    {
        return ['id' => $id, 'etag' => '"r1866dbd6f0db1d4563888e01a07b595d"', 'personId' => self::OTHER, 'name' => $name, 'assignedAt' => self::at('-30 days'), 'unassignedAt' => null, 'assignedBy' => null, ...$fields];
    }
}
