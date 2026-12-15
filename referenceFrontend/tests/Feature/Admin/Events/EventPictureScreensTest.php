<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Enums\PictureField;
use App\Http\Controllers\Admin\Events\ShowEvent;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\Events\EventWords;
use App\Support\Kit\FileUploads;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * A general event's picture on the admin's screens (docs/design.md EVT-1): the field and the tick on the
 * event's forms, the order the save sends things in, what a refusal draws, the picture at the head of the
 * event's summary, redrawn in place, and the removal of a canceled event's picture from its page. A
 * class's picture is its course's ({@see ClassPictureScreensTest}).
 */
final class EventPictureScreensTest extends EventsScreenTestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** The event's version tag as the save of its fields answers it. */
    private const string SAVED_TAG = '"r5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a"';

    /** A picture's bytes, as a browser sends them. */
    private const string BYTES = "\x89PNG\r\n\x1a\nsample";

    /** The event's page. */
    private const string PAGE = 'http://localhost/admin/events/'.self::EVENT;

    /** The id of the event's picture. */
    private const string PICTURE = 'PicturePicturePicture1';

    /**
     * The event's picture as every answer of the event carries it.
     *
     * @return array{picture: array<string, int|string>}
     */
    private static function withPicture(): array
    {
        return ['picture' => ['id' => self::PICTURE, 'etag' => '"rb328aa0917d9c0fccd1021358a99d4a3"', 'url' => 'https://server.example.org/api/v1/events/'.self::EVENT.'/pictures/'.self::PICTURE, 'width' => 640, 'height' => 360]];
    }

    /**
     * A general event as readEvent answers it: the default event with no course.
     *
     * @param  array<string, mixed>  $managed  Fields of the managed answer to put in place of the defaults.
     * @param  array<string, mixed>  $event  Fields of its calendar part to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function general(array $managed = [], array $event = []): array
    {
        return self::managed($managed, ['type' => 'generalEvent', 'course' => null, ...$event]);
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
     * The form of the general event's facts as its page draws it, unchanged, where people need not
     * register, so it has no prices or seats.
     *
     * @return array<string, mixed>
     */
    private static function unchanged(): array
    {
        $drawn = ['title' => 'Safety class one', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => 'none',
            'private' => '0', 'registration' => 'none', 'agreementsAsked' => '1', 'note' => ''];

        return [...$drawn, 'categoryIds' => [self::CATEGORY], 'type' => '', 'drawn' => $drawn, 'etag' => self::EVENT_TAG];
    }

    public function test_the_edit_form_sends_a_file_and_offers_the_tick_only_where_the_event_has_a_picture(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general([], self::withPicture()));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general());

        $with = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $without = $this->get('/admin/events/'.self::EVENT)->assertOk();

        foreach ([$with, $without] as $page) {
            $page->assertSee('enctype="multipart/form-data"', false)->assertSee('type="file"', false)->assertSee('name="picture"', false)->assertSee('<script src="/assets/camera.js?v=', false);
        }
        $with->assertSee('name="removePicture" value="1"', false)->assertSee(EventWords::REMOVE_PICTURE)
            ->assertSee('src="/photos/events/'.self::EVENT.'/pictures/'.self::PICTURE.'" width="640" height="360" alt="Safety class one"', false);
        $without->assertDontSee('name="removePicture"', false)->assertDontSee('data-testid="eventPictureNow"', false);
    }

    public function test_a_save_sends_the_events_fields_first_and_then_the_picture_with_the_tag_the_fields_save_answered(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::SAVED_TAG]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/picture', 200, self::general([], self::withPicture()));

        $this->patch('/admin/events/'.self::EVENT, [...self::unchanged(), 'note' => 'Bring gloves.', 'picture' => self::chosen()])
            ->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'Event saved');

        $this->assertSame(['PATCH /api/v1/events/'.self::EVENT, 'PUT /api/v1/events/'.self::EVENT.'/picture'], $this->changes());
        $this->assertSame(self::BYTES, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/picture')[0]['body']);
        $this->assertSame(self::EVENT_TAG, $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[0]['headers']['If-Match'] ?? null, 'The fields go with the tag the form was drawn with.');
        $this->assertSame(self::SAVED_TAG, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/picture')[0]['headers']['If-Match'] ?? null, 'The picture goes with the tag the fields\' save answered, read nothing again.');
    }

    public function test_the_tick_removes_the_picture_and_nothing_else_is_sent_where_nothing_else_changed(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('DELETE', '/api/v1/events/'.self::EVENT.'/picture', 200, self::general());

        $this->patch('/admin/events/'.self::EVENT, [...self::unchanged(), 'removePicture' => '1'])
            ->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'Event saved');

        $this->assertSame(['DELETE /api/v1/events/'.self::EVENT.'/picture'], $this->changes());
    }

    public function test_a_tick_sent_again_after_the_picture_is_gone_is_done(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('DELETE', '/api/v1/events/'.self::EVENT.'/picture', 404, self::refused('notFound', 'This was not found.'));

        $this->patch('/admin/events/'.self::EVENT, [...self::unchanged(), 'removePicture' => '1'])
            ->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'Event saved');
    }

    public function test_the_tick_is_kept_where_the_save_of_the_fields_is_refused(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general([], self::withPicture()));
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 422, self::refused('privateNotPublished', 'A published event is never made private.'));

        $this->patch('/admin/events/'.self::EVENT, [...self::unchanged(), 'note' => 'Typed.', 'removePicture' => '1'])->assertRedirect(self::PAGE);

        $tick = HTMLDocument::createFromString((string) $this->get(self::PAGE)->assertOk()->getContent(), LIBXML_NOERROR)->querySelector('[data-testid="removePicture"]');
        $this->assertNotNull($tick);
        $this->assertTrue($tick->hasAttribute('checked'), 'A tick set before a refused save is still set.');
        $this->assertSame(['PATCH /api/v1/events/'.self::EVENT], $this->changes());
    }

    public function test_a_file_chosen_with_the_tick_set_is_refused_before_anything_is_sent(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general([], self::withPicture()));

        $response = $this->patch('/admin/events/'.self::EVENT, [...self::unchanged(), 'note' => 'Typed.', 'removePicture' => '1', 'picture' => self::chosen()]);

        $response->assertRedirect(self::PAGE);
        $this->assertSame([], $this->changes());
        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee(EventWords::PICTURE_OR_REMOVE)->assertSee('Typed.')->assertDontSee('data-testid="refusal"', false);
    }

    public function test_a_picture_that_did_not_arrive_is_said_beside_the_field_in_the_readers_words_and_nothing_is_sent(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $chosen = UploadedFile::fake()->createWithContent('picture.png', 'partial');
        $tooLarge = new UploadedFile($chosen->getPathname(), 'picture.png', 'image/png', UPLOAD_ERR_INI_SIZE, true);
        $words = $this->app->make(FileUploads::class)->notArrived();

        $this->call('PATCH', self::PAGE, [...self::unchanged(), 'note' => 'Typed.'], [], ['picture' => $tooLarge])->assertRedirect(self::PAGE);

        $this->assertSame([], $this->changes());
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringContainsString('<div class="invalid-feedback" id="eventFacts-picture-error">'.e($words).'</div>', $html);
        $this->assertStringContainsString('data-mh-picture-bytes="'.PictureField::EventPicture->mostBytes().'" data-mh-picture-side="'.PictureField::EventPicture->longestSide().'"', $html);
    }

    public function test_a_file_as_the_request_holds_it_is_read_and_sent(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/picture', 200, self::general([], self::withPicture()));
        $chosen = UploadedFile::fake()->createWithContent('picture.png', self::BYTES);
        $asTheRequestHoldsIt = new \Symfony\Component\HttpFoundation\File\UploadedFile($chosen->getPathname(), 'picture.png', 'image/png', UPLOAD_ERR_OK, true);

        $this->call('PATCH', self::PAGE, self::unchanged(), [], ['picture' => $asTheRequestHoldsIt])->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'Event saved');

        $this->assertSame(self::BYTES, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/picture')[0]['body']);
    }

    public function test_a_refused_save_of_the_fields_sends_no_picture_and_asks_for_it_again(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 422, self::refused('privateNotPublished', 'A published event is never made private.'));

        $this->patch('/admin/events/'.self::EVENT, [...self::unchanged(), 'note' => 'Typed.', 'picture' => self::chosen()])->assertRedirect(self::PAGE);

        $this->assertSame(['PATCH /api/v1/events/'.self::EVENT], $this->changes());
        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee('A published event is never made private.')->assertSee(EventWords::PICTURE_AGAIN)->assertSee('Typed.');
    }

    public function test_a_picture_refused_on_edit_draws_the_form_again_from_the_event_as_it_stands_with_the_servers_words(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general([], ['note' => 'Bring gloves.']));
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/picture', 422, self::refused('fileRefused', 'This file is not a picture that can be used.'));

        $this->patch('/admin/events/'.self::EVENT, [...self::unchanged(), 'note' => 'Bring gloves.', 'picture' => self::chosen()])->assertRedirect(self::PAGE);

        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee(EventWords::OTHERS_SAVED)->assertSee('This file is not a picture that can be used.')->assertSee('name="drawn[note]" value="Bring gloves."', false)->assertDontSee('data-testid="refusal"', false);
        $this->assertMatchesRegularExpression('/is-invalid" id="eventFacts-picture"/', (string) $page->getContent());
    }

    public function test_a_picture_chosen_before_the_second_factor_dialog_is_asked_for_again_beside_its_field_once_the_rest_saved(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general([], ['note' => 'Bring gloves.']));
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 403, self::refused('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainAnswers', 204, null);

        $this->from(self::PAGE)->patch('/admin/events/'.self::EVENT, [...self::unchanged(), 'note' => 'Bring gloves.', 'picture' => self::chosen()])->assertRedirect(self::PAGE);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog);
        $this->from(self::PAGE)->patch('/admin/events/'.self::EVENT, [Reauthentications::STATE_FIELD => $dialog['state'], Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertRedirect(self::PAGE);

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/picture'), 'No picture waits through the dialog, so none is sent.');
        $this->assertCount(2, $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT));
        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee(EventWords::OTHERS_SAVED)->assertSee(EventWords::PICTURE_AGAIN)->assertDontSee('data-testid="refusal"', false);
        $this->assertMatchesRegularExpression('/is-invalid" id="eventFacts-picture"/', (string) $page->getContent());
    }

    public function test_a_new_event_sends_its_picture_once_made_and_a_picture_refused_goes_on_to_the_event_with_a_notice_that_stays(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('POST', '/api/v1/events', 201, self::general());
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/picture', 422, self::refused('fileRefused', 'This file is not a picture that can be used.'));
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general());

        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'courseId' => 'none', 'title' => 'Safety class one', 'picture' => self::chosen()])->assertRedirect(self::PAGE);

        $this->assertSame(['POST /api/v1/events', 'PUT /api/v1/events/'.self::EVENT.'/picture'], $this->changes());
        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee('role="alert" data-mh-notice data-testid="pictureNotSaved">The event was created. Its picture was not saved: This file is not a picture that can be used. Add it on its page.</div>', false);
    }

    public function test_the_card_picture_draws_the_picture_small_or_says_there_is_none_beside_its_field(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general([], self::withPicture()));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general());

        $with = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowEvent::SAVED))->assertOk()->getContent(), ShowEvent::FORM_PART);
        $without = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowEvent::FORM_PART);

        $this->assertStringContainsString('src="/photos/events/'.self::EVENT.'/pictures/'.self::PICTURE.'" width="640" height="360"', $with);
        $this->assertStringContainsString('data-testid="eventPictureCamera"', $with);
        $this->assertStringContainsString('data-testid="removePicture"', $with);
        $this->assertStringContainsString(EventWords::NO_PICTURE, $without);
        $this->assertStringNotContainsString('id="removeEventPicture"', $with.$without, 'An event that is not canceled sets and removes its picture with Save.');
    }

    public function test_a_canceled_events_picture_is_removed_from_its_page_and_setting_one_is_drawn_disabled(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventTextEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $canceled = ['cancellation' => ['reason' => 'The room flooded.', 'canceledAt' => self::at('-1 hour')], ...self::withPicture()];
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['state' => 'canceled'], $canceled));
        $this->api->respond('DELETE', '/api/v1/events/'.self::EVENT.'/picture', 200, self::general());

        $page = $this->get(self::PAGE)->assertOk();
        $this->call('DELETE', self::PAGE.'/picture', ['etag' => self::EVENT_TAG], [], [], InPlace::pressed(ShowEvent::PICTURE, self::PAGE))->assertNoContent();

        $html = (string) $page->getContent();
        $this->assertStringContainsString('data-mh-target="'.ShowEvent::PICTURE.'"', InPlace::part($html, ShowEvent::PEOPLE), 'It stands after the form, since its box asks first.');
        $this->assertStringNotContainsString('removeEventPicture', InPlace::part($html, ShowEvent::FORM_PART));
        $page->assertSee('action="http://localhost/admin/events/'.self::EVENT.'/picture"', false);
        $setting = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="setEventPicture"]');
        $this->assertNotNull($setting);
        $this->assertTrue($setting->hasAttribute('disabled'));
        $this->assertSame(EventWords::CANCELED_PICTURE, $setting->getAttribute('title'));
        $this->assertSame(['DELETE /api/v1/events/'.self::EVENT.'/picture'], $this->changes());
    }

    public function test_a_person_who_may_not_manage_events_sees_remove_the_picture_disabled(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $canceled = ['cancellation' => ['reason' => 'The room flooded.', 'canceledAt' => self::at('-1 hour')], ...self::withPicture()];
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['state' => 'canceled'], $canceled));

        self::assertControlDisabled($this->get(self::PAGE)->assertOk(), 'removeEventPicture');
    }

    public function test_the_events_instructor_who_may_not_manage_events_is_offered_remove_the_picture(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $instructor = ['id' => $this->personId, 'etag' => self::SAMPLE_TAG, 'name' => self::ACCOUNT_NAME, 'photoUrl' => null];
        $canceled = ['cancellation' => ['reason' => 'The room flooded.', 'canceledAt' => self::at('-1 hour')], 'instructors' => [$instructor], ...self::withPicture()];
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['state' => 'canceled'], $canceled));
        foreach (['timeEntries', 'registrations', 'purchases', 'waitlistEntries'] as $list) {
            $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/'.$list, 200, A::list([]));
        }

        $this->get(self::PAGE)->assertOk()->assertSee('<details class="mh-confirm-action" id="removeEventPicture"', false);
    }
}
