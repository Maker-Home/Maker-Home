<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use Illuminate\Http\UploadedFile;

/**
 * A session's description and picture on the session's forms: they are its program's, so no form of a
 * session asks either. In their place the card Set on the program draws the program's picture small where it
 * has one, under the line that says so, with Open the program, drawn disabled for a person who may not change
 * programs. New session asks a picture only for a new program, among its fields.
 */
final class ClassPictureScreensTest extends SessionsScreenTestCase
{
    /** The line the card Set on the program draws over the program's facts. */
    private const string LINE = 'Its name, description, picture, categories, who can come, prices, seats and store items are the program\'s, for every session of it.';

    /** The id of the program's picture. */
    private const string PICTURE = 'ProgramPictureProgramPic';

    /**
     * The program as readProgram answers it, with its picture.
     *
     * @return array<string, mixed>
     */
    private static function pictured(): array
    {
        return ['etag' => '"r9f76e4d2257c0ab20756c533c26a38c8"', ...self::program(self::PROGRAM, 'Sample program'), 'picture' => ['id' => self::PICTURE, 'etag' => '"r8185df34f56a01a91133834e14358c06"', 'url' => 'https://server.example.org/api/v1/programs/'.self::PROGRAM.'/pictures/'.self::PICTURE, 'width' => 640, 'height' => 360]];
    }

    /**
     * Assert a class's form asks no description and no picture, and draws the program's picture and the line.
     *
     * @param  string  $html  The form's page.
     */
    private static function assertTheProgramsOwn(string $html): void
    {
        self::assertStringNotContainsString('name="picture"', $html);
        self::assertStringNotContainsString('name="removePicture"', $html);
        self::assertStringNotContainsString('name="description"', $html);
        self::assertStringContainsString(self::LINE, $html);
        self::assertStringContainsString('src="/photos/programs/'.self::PROGRAM.'/pictures/'.self::PICTURE.'" width="640" height="360" alt="Sample program"', $html);
    }

    public function test_a_classs_edit_form_asks_no_description_or_picture_and_draws_the_programs_with_a_link_to_edit_the_program(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsProgramCreate, PermissionKey::EventsProgramDelete, PermissionKey::EventsProgramEdit, PermissionKey::EventsProgramInstructorCreate, PermissionKey::EventsProgramInstructorDelete, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::pictured());
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed([], ['picture' => ['id' => self::PICTURE, 'etag' => '"r8185df34f56a01a91133834e14358c06"', 'url' => 'https://server.example.org/api/v1/sessions/'.self::EVENT.'/pictures/'.self::PICTURE, 'width' => 640, 'height' => 360]]));

        $html = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();

        self::assertTheProgramsOwn($html);
        $this->assertMatchesRegularExpression('#href="http://localhost/admin/programs/'.self::PROGRAM.'"[^>]*data-testid="openProgram"[^>]*>\s*Open the program\s*</a>#', $html);
    }

    public function test_a_class_saved_with_a_file_sends_no_picture(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $drawn = ['programId' => self::PROGRAM, 'private' => '0', 'registration' => 'here', 'note' => ''];

        $this->patch('/admin/sessions/'.self::EVENT, ['etag' => self::EVENT_TAG, ...$drawn, 'type' => 'class', 'drawn' => $drawn, 'picture' => UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\nsample")])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/sessions/'.self::EVENT.'/picture'));
    }

    public function test_edit_the_program_is_drawn_disabled_for_a_person_who_may_not_change_programs(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());

        self::assertControlDisabled($this->get('/admin/sessions/'.self::EVENT)->assertOk(), 'openProgram');
    }

    public function test_schedule_a_class_asks_no_description_or_picture_and_draws_the_programs(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsProgramCreate, PermissionKey::EventsProgramDelete, PermissionKey::EventsProgramEdit, PermissionKey::EventsProgramInstructorCreate, PermissionKey::EventsProgramInstructorDelete);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::pictured());

        self::assertTheProgramsOwn((string) $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk()->getContent());
    }

    public function test_the_new_session_form_asks_a_picture_only_among_a_new_programs_fields(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsProgramCreate, PermissionKey::EventsProgramDelete, PermissionKey::EventsProgramEdit, PermissionKey::EventsProgramInstructorCreate, PermissionKey::EventsProgramInstructorDelete);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="newProgramFields".*name="picture"#s', $html, 'The picture is a new program\'s.');
        $this->assertSame(1, substr_count($html, 'name="picture"'));
        $this->assertStringNotContainsString(self::LINE, $html, 'No program is known as the page is drawn.');
    }
}
