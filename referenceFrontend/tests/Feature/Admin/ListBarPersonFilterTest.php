<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\Lists\ListUrl;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * A list's filter of a person (docs/design.md ADM-1), on the programs' Instructor, with the API faked: its
 * pill names the person chosen, the signed-in person's own name with no call, another's read once where
 * the person may see people, and "Unknown person" otherwise, with nothing called; an id of another shape
 * is mended out of the address; "Find a person…" opens the kit's search of the roll, drawn disabled for a
 * person who may not list people; and the search lists the people found, each a link that sets the field
 * and keeps the open view, and answers a list not found for an address or a field it cannot use.
 */
final class ListBarPersonFilterTest extends AdminScreenTestCase
{
    /** Who opens the programs and is shown the instructor filter, and may see and list people. */
    private const array SEES_ALL = ['events.program.view', 'events.programInstructor.view', 'members.person.view', 'members.personPhoto.view', 'members.person.identify', 'members.personList.view'];

    public function test_the_pill_names_the_person_chosen_and_the_list_is_read_for_them(): void
    {
        $this->signInHolding(self::SEES_ALL);
        $alex = A::id('alex');
        $this->api->respond('GET', '/api/v1/people/'.$alex, 200, ['displayName' => 'Alex Rivera'] + self::ownRecord($alex));
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([]));

        $html = (string) $this->get('/admin/programs?instructorId='.$alex)->assertOk()->getContent();

        $this->assertSame([['instructorId' => $alex, 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/programs'), 'query'));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/people/'.$alex), 'The name is read once.');
        $pill = self::between($html, 'data-testid="pill-instructorId"', '</details>');
        $this->assertStringContainsString('>Instructor: Alex Rivera<', $pill);
        $this->assertMatchesRegularExpression('#name="instructorId" value="'.$alex.'" checked>\s*<span>Alex Rivera</span>#', $pill);
        $find = 'http://localhost/admin/list-views/people?'.http_build_query([ListUrl::FIELD => '/admin/programs?instructorId='.$alex, 'field' => 'instructorId']);
        $this->assertStringContainsString('href="'.e($find).'" data-mh-modal data-mh-page data-mh-person-find="instructorId" data-testid="findPerson-instructorId">Find a person…</a>', $pill);
    }

    public function test_the_pill_names_the_signed_in_person_with_no_call(): void
    {
        $this->signInHolding(self::SEES_ALL, name: 'Sam Self');
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([]));

        $html = (string) $this->get('/admin/programs?instructorId='.$this->personId)->assertOk()->getContent();

        $this->assertStringContainsString('>Instructor: Sam Self<', self::between($html, 'data-testid="pill-instructorId"', '</details>'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId));
    }

    public function test_the_pill_says_unknown_person_where_the_name_cannot_be_read_and_calls_nothing_without_the_permission(): void
    {
        $alex = A::id('alex');
        $this->signInHolding(['events.program.view', 'events.programInstructor.view']);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([]));

        $html = (string) $this->get('/admin/programs?instructorId='.$alex)->assertOk()->getContent();

        $this->assertStringContainsString('>Instructor: Unknown person<', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$alex), 'Nobody who may not see people is read a name.');
        $this->assertStringContainsString('disabled title="'.NoPermission::WORDS.'" data-testid="findPerson-instructorId">Find a person…', $html, 'Find a person… is drawn disabled for a person who may not list people.');
    }

    public function test_the_pill_says_unknown_person_where_the_read_of_the_name_is_refused(): void
    {
        $alex = A::id('alex');
        $this->signInHolding(['events.program.view', 'events.programInstructor.view', 'members.person.view', 'members.personPhoto.view']);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/people/'.$alex, 404, A::refusal('notFound', 'There is no such person.'));

        $this->assertStringContainsString('>Instructor: Unknown person<', (string) $this->get('/admin/programs?instructorId='.$alex)->assertOk()->getContent());
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/people/'.$alex));
    }

    public function test_an_id_of_another_shape_is_mended_out_of_the_address(): void
    {
        $this->signInHolding(self::SEES_ALL);

        $this->get('/admin/programs?scheduled=yes&instructorId=not-an-id')->assertRedirect('http://localhost/admin/programs?scheduled=yes');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/programs'));
    }

    public function test_the_search_lists_the_people_found_each_setting_the_field_and_keeping_the_open_view(): void
    {
        $this->signInHolding(self::SEES_ALL);
        $view = A::id('view');
        $from = '/admin/programs?scheduled=yes&cursor=pageTwo&view='.$view;
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('alex', 'Alex Rivera'), A::person('signedIn', self::ACCOUNT_NAME)], 'peopleNext'));

        $html = (string) $this->get('/admin/list-views/people?'.http_build_query([ListUrl::FIELD => $from, 'field' => 'instructorId', 'search' => 'al']))->assertOk()->getContent();

        $this->assertSame([['search' => 'al', 'limit' => '10', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/people'), 'query'));
        $set = 'http://localhost/admin/programs?scheduled=yes&amp;instructorId=';
        $this->assertStringContainsString('href="'.$set.A::id('alex').'&amp;view='.$view.'" data-mh-person-pick data-mh-combobox-act data-field="instructorId" data-id="'.A::id('alex').'" data-name="Alex Rivera" data-testid="pickPerson">Pick<span class="visually-hidden"> Alex Rivera</span></a>', $html);
        $this->assertStringContainsString('href="'.$set.$this->personId.'&amp;view='.$view.'"', $html, 'The person themselves is among the people found.');
        $this->assertStringContainsString('data-mh-modal-stays', $html);
        $this->assertStringContainsString('cursor=peopleNext', $html);
    }

    public function test_the_search_answers_a_list_not_found_for_an_address_or_a_field_it_cannot_use(): void
    {
        $this->signInHolding(self::SEES_ALL);
        $asked = [
            [ListUrl::FIELD => '/admin/nowhere', 'field' => 'instructorId'],
            [ListUrl::FIELD => '/admin/programs', 'field' => 'scheduled'],
            [ListUrl::FIELD => '/admin/programs', 'field' => 'nothing'],
        ];
        foreach ($asked as $query) {
            $this->get('/admin/list-views/people?'.http_build_query($query))->assertNotFound()->assertSee('This list was not found.');
        }
    }

    public function test_the_search_answers_a_list_not_found_for_a_person_not_shown_the_field(): void
    {
        $this->signInHolding(['events.program.view', 'members.person.identify', 'members.personList.view']);

        $this->get('/admin/list-views/people?'.http_build_query([ListUrl::FIELD => '/admin/programs', 'field' => 'instructorId', 'search' => 'al']))->assertNotFound();
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people'));
    }

    /**
     * The part of a page from one string to the next after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part starts.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, 'The page draws '.$to.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }
}
