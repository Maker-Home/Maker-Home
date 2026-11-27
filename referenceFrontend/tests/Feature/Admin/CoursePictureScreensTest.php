<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\PictureField;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\Events\EventWords;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Admin\Events\EventsScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CourseAnswers as C;

/**
 * A course's picture on the admin's screens, which every class of it shows as its own: the field on the
 * new course's form and on Edit, the picture it has drawn small with Remove the picture, the order a save
 * sends things in, a refusal of the picture beside its field, the picture on the course's page, and the
 * admin's address of it.
 */
final class CoursePictureScreensTest extends AdminScreenTestCase
{
    private const string VIEW = 'events.course.view';

    private const array MANAGE = ['events.course.create', 'events.course.delete', 'events.course.edit', 'events.courseInstructor.create', 'events.courseInstructor.delete'];

    /** A picture's bytes, as a browser sends them. */
    private const string BYTES = "\x89PNG\r\n\x1a\nsample";

    /** The course's path at the API. */
    private const string AT_THE_API = '/api/v1/courses/coursexxxxxxxxxxxxxxxx';

    /** The course's page. */
    private const string PAGE = 'http://localhost/admin/courses/coursexxxxxxxxxxxxxxxx';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/eventCategories', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/rosterTypes', 200, EventsScreenTestCase::rosterTypes());
        $this->api->fallback('GET', self::AT_THE_API.'/instructors', 200, A::list([]));
    }

    /**
     * A file chosen in the picture field.
     */
    private static function chosen(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('picture.png', self::BYTES);
    }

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

    /**
     * The edit form as its page draws it, unchanged, with what was typed otherwise put in place.
     *
     * @param  array<string, mixed>  $typed  What was typed otherwise.
     * @return array<string, mixed>
     */
    private static function edited(array $typed = []): array
    {
        $drawn = ['name' => 'Safety class one', 'description' => "How to use the sample machine safely.\nBring closed shoes.", 'memberPrice' => '0.00', 'nonmemberPrice' => '', 'materialsFee' => '', 'lengthMinutes' => '120', 'seats' => '6'];

        return [...$drawn, 'currency' => 'USD', 'drawn' => $drawn, 'etag' => C::ETAG, ...$typed];
    }

    public function test_the_forms_draw_the_picture_field_and_the_edit_form_the_picture_it_has_with_remove_the_picture(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->answer('GET', self::AT_THE_API, 200, C::course('course', ['picture' => C::picture('picture')]));

        $new = (string) $this->get('/admin/courses/new')->assertOk()->getContent();
        $edit = (string) $this->get(self::PAGE)->assertOk()->getContent();

        foreach ([$new, $edit] as $html) {
            $this->assertStringContainsString('enctype="multipart/form-data"', $html);
            $this->assertStringContainsString('name="picture"', $html);
            $this->assertStringContainsString('data-mh-picture-bytes="'.PictureField::CoursePicture->mostBytes().'" data-mh-picture-side="'.PictureField::CoursePicture->longestSide().'"', $html);
        }
        $this->assertLessThan(strpos($new, 'name="picture"'), strpos($new, 'name="seats"'), 'The new course\'s fields come first and the picture after.');
        $this->assertLessThan(strpos($edit, 'name="picture"'), strpos($edit, 'name="description"'), 'On the course\'s page the picture stands in About it, after its description.');
        $this->assertStringNotContainsString('name="removePicture"', $new);
        $this->assertStringContainsString('src="'.self::PAGE.'/pictures/'.A::id('picture').'" width="640" height="360" alt="Safety class one"', $edit);
        $this->assertStringContainsString('name="removePicture" value="1"', $edit);
        $this->assertStringContainsString(EventWords::REMOVE_PICTURE, $edit);
    }

    public function test_a_new_course_is_made_first_and_its_picture_set_after(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->answer('POST', '/api/v1/courses', 201, C::course('course'));
        $this->api->answer('PUT', self::AT_THE_API.'/picture', 200, C::course('course', ['picture' => C::picture('picture')]));

        $this->post('/admin/courses', ['name' => 'Safety class one', 'currency' => 'USD', 'idempotencyKey' => str_repeat('k', 20), 'picture' => self::chosen()])
            ->assertRedirect(self::PAGE)->assertSessionHas(AdminFeedback::DONE, 'The course was created.');

        $this->assertSame(['POST /api/v1/courses', 'PUT '.self::AT_THE_API.'/picture'], $this->changes());
        $this->assertSame(self::BYTES, $this->api->callsTo('PUT', self::AT_THE_API.'/picture')[0]['body']);
    }

    public function test_an_edit_sends_the_fields_first_and_then_replaces_the_picture_with_the_tag_the_fields_save_answered(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->answer('PATCH', self::AT_THE_API, 200, [...C::course('course', ['name' => 'Safety class two']), 'etag' => '"r5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a"']);
        $this->api->answer('PUT', self::AT_THE_API.'/picture', 200, C::course('course', ['name' => 'Safety class two', 'picture' => C::picture('newPicture')]));

        $this->patch(self::PAGE, self::edited(['name' => 'Safety class two', 'picture' => self::chosen()]))
            ->assertRedirect(self::PAGE)->assertSessionHas(AdminFeedback::DONE, 'The course was changed.');

        $this->assertSame(['PATCH '.self::AT_THE_API, 'PUT '.self::AT_THE_API.'/picture'], $this->changes());
        $this->assertSame(C::ETAG, $this->api->callsTo('PATCH', self::AT_THE_API)[0]['headers']['If-Match'] ?? null, 'The fields go with the tag the form was drawn with.');
        $this->assertSame('"r5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a"', $this->api->callsTo('PUT', self::AT_THE_API.'/picture')[0]['headers']['If-Match'] ?? null, 'The picture goes with the tag the fields\' save answered.');
    }

    public function test_the_tick_removes_the_picture_and_nothing_else_is_sent_where_nothing_else_changed(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->answer('DELETE', self::AT_THE_API.'/picture', 200, C::course('course'));

        $this->patch(self::PAGE, self::edited(['removePicture' => '1']))
            ->assertRedirect(self::PAGE)->assertSessionHas(AdminFeedback::DONE, 'The picture was removed.');

        $this->assertSame(['DELETE '.self::AT_THE_API.'/picture'], $this->changes());
    }

    public function test_a_picture_refused_is_said_beside_its_field_with_the_line_that_the_other_changes_were_saved(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->answer('PATCH', self::AT_THE_API, 200, C::course('course', ['name' => 'Safety class two']));
        $this->api->answer('PUT', self::AT_THE_API.'/picture', 422, A::refusal('fileRefused', 'This file is not a picture that can be used.'));
        $this->api->fallback('GET', self::AT_THE_API, 200, C::course('course', ['name' => 'Safety class two']));

        $this->patch(self::PAGE, self::edited(['name' => 'Safety class two', 'picture' => self::chosen()]))->assertRedirect(self::PAGE);

        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee(EventWords::OTHERS_SAVED)->assertSee('This file is not a picture that can be used.')->assertDontSee('data-testid="refusal"', false);
        $this->assertMatchesRegularExpression('/is-invalid" id="course-picture"/', (string) $page->getContent());
    }

    public function test_a_picture_chosen_before_the_second_factor_dialog_is_asked_for_again_beside_its_field_once_the_rest_saved(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->answer('PATCH', self::AT_THE_API, 403, A::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->answer('PATCH', self::AT_THE_API, 200, C::course('course', ['name' => 'Safety class two']));
        $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainAnswers', 204, null);
        $this->api->fallback('GET', self::AT_THE_API, 200, C::course('course', ['name' => 'Safety class two']));

        $this->from(self::PAGE)->patch(self::PAGE, self::edited(['name' => 'Safety class two', 'picture' => self::chosen()]))->assertRedirect(self::PAGE);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog);
        $this->from(self::PAGE)->patch(self::PAGE, [Reauthentications::STATE_FIELD => $dialog['state'], Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertRedirect(self::PAGE);

        $this->assertSame(['PATCH '.self::AT_THE_API, 'POST /api/v1/frontendReauthentications/secondFactorAgainSteps', 'POST /api/v1/frontendReauthentications/secondFactorAgainAnswers', 'PATCH '.self::AT_THE_API], $this->changes(),
            'No picture waits through the dialog, so none is sent.');
        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee(EventWords::OTHERS_SAVED)->assertSee(EventWords::PICTURE_AGAIN)->assertDontSee('data-testid="refusal"', false);
        $this->assertMatchesRegularExpression('/is-invalid" id="course-picture"/', (string) $page->getContent());
    }

    public function test_the_course_page_shows_its_picture_from_the_admins_address(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->answer('GET', self::AT_THE_API, 200, C::course('course', ['picture' => C::picture('picture')]));

        $this->get(self::PAGE)->assertOk()
            ->assertSee('src="'.self::PAGE.'/pictures/'.A::id('picture').'" width="640" height="360" alt="Safety class one" data-testid="coursePictureNow"', false);
    }

    public function test_the_admins_address_gives_the_picture_the_server_gives_and_nothing_where_it_refuses(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->answerFile('GET', self::AT_THE_API.'/pictures/'.A::id('picture'), self::BYTES, 'image/png', 'picture.png');
        $this->api->answer('GET', self::AT_THE_API.'/pictures/'.A::id('earlier'), 404, A::refusal('notFound', 'This was not found.'));

        $answer = $this->get(self::PAGE.'/pictures/'.A::id('picture'))->assertOk();
        $this->get(self::PAGE.'/pictures/'.A::id('earlier'))->assertNotFound();

        $this->assertSame(self::BYTES, $answer->getContent());
        $answer->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}
