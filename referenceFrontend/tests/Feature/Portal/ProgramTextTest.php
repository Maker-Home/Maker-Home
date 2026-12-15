<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\ShowProgramText;
use App\Services\Admin\AdminFeedback;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ProgramAnswers as C;

/**
 * Edit the program, on the member's side: the page where a person on a program's list of instructors
 * changes its description and its picture, which every class of it shows as its own. Its save sends the
 * description first and the picture after, and lands where it was opened from. A person not on the list
 * is told only that its instructors can edit it.
 */
final class ProgramTextTest extends PortalTestCase
{
    /** A picture's bytes, as a browser sends them. */
    private const string BYTES = "\x89PNG\r\n\x1a\nsample";

    /** The program's path at the API. */
    private const string AT_THE_API = '/api/v1/programs/programxxxxxxxxxxxxxxx';

    /** The page. */
    private const string PAGE = 'http://localhost/portal/teaching/programs/programxxxxxxxxxxxxxxx/text';

    /**
     * The calls that change something, in the order they were sent.
     *
     * @return list<string>
     */
    private function changes(): array
    {
        return array_values(array_map(static fn (array $call): string => $call['method'].' '.$call['path'],
            array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')));
    }

    public function test_the_page_draws_the_description_and_the_picture_for_a_listed_instructor(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::AT_THE_API, 200, C::program('program', ['yours' => C::yoursAsInstructor(), 'picture' => C::picture('picture')]));

        $html = (string) $this->get(self::PAGE.'?sessionId='.A::id('woodClass'))->assertOk()->getContent();

        $this->assertStringContainsString('Bring closed shoes.</textarea>', $html);
        $this->assertStringContainsString('Say here what to bring and what to wear, and the materials.', $html);
        $this->assertStringContainsString('enctype="multipart/form-data"', $html);
        $this->assertStringContainsString('name="picture"', $html);
        $this->assertStringContainsString('src="/photos/programs/'.A::id('program').'/pictures/'.A::id('picture').'" width="640" height="360"', $html);
        $this->assertStringContainsString('name="removePicture" value="1"', $html);
        $this->assertStringContainsString('<input type="hidden" name="sessionId" value="'.A::id('woodClass').'">', $html);
        $this->assertStringContainsString('href="http://localhost/portal/teaching/'.A::id('woodClass').'" data-mh-modal-close>Cancel</a>', $html);
    }

    public function test_a_save_sends_the_description_first_and_then_the_picture_with_the_tag_its_save_answered_and_lands_on_the_card(): void
    {
        $this->signInAsMember();
        $saved = '"r7c7c7c7c7c7c7c7c7c7c7c7c7c7c7c7c"';
        $this->api->respond('PATCH', self::AT_THE_API.'/text', 200, [...C::program('program', ['description' => 'Bring gloves and closed shoes.', 'yours' => C::yoursAsInstructor()]), 'etag' => $saved]);
        $this->api->respond('PUT', self::AT_THE_API.'/picture', 200, C::program('program', ['yours' => C::yoursAsInstructor(), 'picture' => C::picture('picture')]));

        $this->patch(self::PAGE, [
            'sessionId' => A::id('woodClass'), 'etag' => C::ETAG, 'drawn' => ['description' => 'Bring closed shoes.'], 'description' => 'Bring gloves and closed shoes.',
            'picture' => UploadedFile::fake()->createWithContent('picture.png', self::BYTES),
        ])->assertRedirect('http://localhost/portal/teaching/'.A::id('woodClass'))->assertSessionHas(AdminFeedback::DONE, 'Program saved');

        $this->assertSame(['PATCH '.self::AT_THE_API.'/text', 'PUT '.self::AT_THE_API.'/picture'], $this->changes());
        $this->assertSame(['description' => 'Bring gloves and closed shoes.'], $this->api->callsTo('PATCH', self::AT_THE_API.'/text')[0]['body']);
        $this->assertSame(self::BYTES, $this->api->callsTo('PUT', self::AT_THE_API.'/picture')[0]['body']);
        $this->assertSame(C::ETAG, $this->api->callsTo('PATCH', self::AT_THE_API.'/text')[0]['headers']['If-Match'] ?? null);
        $this->assertSame($saved, $this->api->callsTo('PUT', self::AT_THE_API.'/picture')[0]['headers']['If-Match'] ?? null, 'The picture goes with the tag the description\'s save answered.');
    }

    public function test_the_tick_alone_removes_the_picture_and_lands_on_classes(): void
    {
        $this->signInAsMember();
        $this->api->respond('DELETE', self::AT_THE_API.'/picture', 200, C::program('program', ['yours' => C::yoursAsInstructor()]));

        $this->patch(self::PAGE, ['etag' => C::ETAG, 'drawn' => ['description' => 'Bring closed shoes.'], 'description' => 'Bring closed shoes.', 'removePicture' => '1'])
            ->assertRedirect('http://localhost/portal/classes')->assertSessionHas(AdminFeedback::DONE, 'Program saved');

        $this->assertSame(['DELETE '.self::AT_THE_API.'/picture'], $this->changes());
    }

    public function test_a_person_not_on_the_list_of_instructors_is_told_only_its_instructors_can_edit_it(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::AT_THE_API, 200, C::program('program'));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee(ShowProgramText::ONLY_INSTRUCTORS)->assertDontSee('name="description"', false)->assertDontSee('name="picture"', false);
    }
}
