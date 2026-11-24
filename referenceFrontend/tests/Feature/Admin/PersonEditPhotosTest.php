<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\PersonPhotoInput;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * A person's photo and private photo (docs/design.md MEM-13, MEM-18): the person's page draws each where it
 * did, with no press of its own, and the person's one Edit holds a group for each, saved by its one Save after
 * the other changes, the photo before the private photo, each with the tag the call before answered. A group
 * the caller may not change is drawn disabled, its picture neither read nor drawn, and nothing of it is sent.
 * A picture's bytes and its address are checked without being printed where a check fails.
 */
final class PersonEditPhotosTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string FORM = self::PAGE.'/details/edit';

    private const string SAVE = self::PAGE.'/details';

    /** A picture's bytes, as the server would answer them. */
    private const string PICTURE = "\x89PNG\r\n\x1a\nportrait";

    /** The private photo's bytes. */
    private const string PRIVATE_PICTURE = "\x89PNG\r\n\x1a\nsample";

    /** When the private photo was taken, as the person's record says. */
    private const array TAKEN = ['takenAt' => '2030-01-15T09:30:00Z', 'takenBy' => null];

    /** The display name as the form draws it, sent unchanged, so the form's other fields send nothing. */
    private const array UNCHANGED = ['displayName' => 'Sample Person', 'drawn' => ['displayName' => 'Sample Person']];

    /** The tags the calls of one save answer, in turn. */
    private const array TAGS = ['"r11111111111111111111111111111111"', '"r22222222222222222222222222222222"', '"r33333333333333333333333333333333"'];

    public function test_the_page_draws_both_pictures_where_it_did_with_no_press_of_their_own(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink, PermissionKey::MembersPrivatePhotoEdit);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['hasPhoto' => true, 'privatePhoto' => self::TAKEN]));
        $this->api->answerFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');
        $this->api->answerFile('GET', self::PERSON.'/privatePhoto', self::PRIVATE_PICTURE, 'image/png', 'privatePhoto.png');

        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $details = InPlace::part($page, 'personDetails');
        $private = InPlace::part($page, 'personPrivatePhoto');

        $this->assertTrue(str_contains($details, 'src="data:image/png;base64,'.base64_encode(self::PICTURE).'" alt="Sample Person\'s photo"'), 'The Details card draws the photo.');
        $this->assertLessThan(strpos($details, '<dt>Email</dt>'), strpos($details, 'data-testid="personPhoto"'), 'The photo comes first in the card.');
        $this->assertTrue(str_contains($private, 'class="mh-private-photo" src="data:image/png;base64,'.base64_encode(self::PRIVATE_PICTURE).'"'), 'The Private photo card draws the private photo.');
        $this->assertStringNotContainsString('orientation', strtolower($private));
        foreach (['changePersonPhoto', 'removePersonPhoto', 'addPersonPhoto', 'replacePrivatePhoto', 'addPrivatePhoto', '/photo/edit', 'privatePhoto/edit'] as $gone) {
            $this->assertStringNotContainsString($gone, $page);
        }
        $this->assertStringContainsString('data-mh-target="'.ShowPerson::DETAILS.'" data-testid="editDetails">Edit</a>', $details);
        $this->assertStringContainsString('personPrivatePhoto', ShowPerson::DETAILS, 'A save of Edit redraws the Private photo card.');
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/photo'));
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/privatePhoto'));
        $this->assertMatchesRegularExpression('#<script src="/assets/camera\.js\?v=\d+" defer></script>#', $page, 'Edit opens in a modal over the page, which takes the picture.');
    }

    public function test_with_none_and_with_a_refused_read_the_page_says_so_and_reads_none_it_need_not(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['hasPhoto' => true]));
        $this->api->answer('GET', self::PERSON.'/photo', 503, self::refusal('unavailable', 'Photos cannot be read just now.'));
        $notShown = self::person(self::OTHER);
        unset($notShown['contactPoints'], $notShown['hasPhoto']);
        $this->api->answer('GET', self::PERSON, 200, $notShown);

        $none = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $refused = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personDetails');
        $notGiven = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personDetails');

        $this->assertStringContainsString('No photo.', InPlace::part($none, 'personDetails'));
        $this->assertStringContainsString('No private photo', InPlace::part($none, 'personPrivatePhoto'));
        $this->assertSame(1, substr_count($refused, 'Photos cannot be read just now.'));
        $this->assertStringNotContainsString('data-testid="personPhoto"', $notGiven);
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/photo'), 'The photo is read only where the record says there is one and the contact details were given.');
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/privatePhoto'));
    }

    public function test_edit_draws_each_group_with_its_picture_its_field_and_the_tick_where_a_photo_was_given(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink, PermissionKey::MembersPrivatePhotoEdit);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['hasPhoto' => true, 'privatePhoto' => self::TAKEN]));
        $this->api->answerFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');
        $this->api->answerFile('GET', self::PERSON.'/privatePhoto', self::PRIVATE_PICTURE, 'image/png', 'privatePhoto.png');
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $with = $this->get(self::FORM)->assertOk();
        $none = $this->get(self::FORM)->assertOk();

        $with->assertSee('enctype="multipart/form-data"', false)
            ->assertSeeInOrder(['data-testid="photoGroup"', '<legend class="form-label">Photo</legend>', 'data-testid="photoGroupPicture"', 'id="details-photo" name="photo"', 'data-mh-camera="details-photo"', 'name="removePhoto" value="1" data-testid="removePhoto"', 'Remove the photo',
                'data-testid="privatePhotoGroup"', '<legend class="form-label">Private photo</legend>', 'data-testid="privatePhotoGroupPicture"', 'id="details-privatePhoto" name="privatePhoto"', 'data-mh-camera="details-privatePhoto"', '>Save</button>'], false);
        $this->assertTrue(str_contains((string) $with->getContent(), 'src="data:image/png;base64,'.base64_encode(self::PRIVATE_PICTURE).'"'), 'Edit draws the private photo on record.');
        $this->assertSame(1, substr_count((string) $with->getContent(), 'name="removePhoto"'), 'Nothing removes a private photo, so it has no tick.');
        $this->assertMatchesRegularExpression('#<script src="/assets/camera\.js\?v=\d+" defer></script>#', (string) $with->getContent());
        $none->assertSee('data-testid="photoGroupNone">No photo.</p>', false)->assertSee('data-testid="privatePhotoGroupNone">No private photo.</p>', false)->assertDontSee('name="removePhoto"', false);
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/photo'));
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/privatePhoto'), 'A picture is read only where the record says there is one.');
    }

    public function test_a_group_the_caller_may_not_change_is_disabled_its_picture_never_read_and_nothing_of_it_is_sent(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['privatePhoto' => self::TAKEN]));
        $this->api->answer('PUT', self::PERSON.'/photo', 200, self::person(self::OTHER, ['hasPhoto' => true]));

        $form = $this->get(self::FORM)->assertOk();
        $this->post(self::SAVE, [...self::UNCHANGED, 'etag' => self::PERSON_TAG, 'photo' => UploadedFile::fake()->createWithContent('photo.png', self::PICTURE),
            'privatePhoto' => UploadedFile::fake()->createWithContent('private.png', self::PRIVATE_PICTURE)])->assertSessionHas('admin.done', 'The photo was saved.');

        $form->assertSee('<fieldset class="mt-3 mb-0" disabled data-testid="privatePhotoGroup">', false)
            ->assertSee('data-testid="privatePhotoGroupNoPermission">'.NoPermission::WORDS.'</div>', false)
            ->assertDontSee('data-testid="privatePhotoGroupPicture"', false);
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/privatePhoto'), 'The private photo is never read for a caller who may not set it.');
        $this->assertSame([], $this->api->callsTo('PUT', self::PERSON.'/privatePhoto'), 'A private photo posted anyway is not sent.');
        $this->assertCount(1, $this->api->callsTo('PUT', self::PERSON.'/photo'));
    }

    public function test_a_caller_who_may_set_the_private_photo_alone_finds_edit_enabled_and_the_photo_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPrivatePhotoEdit);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['hasPhoto' => true]));
        $this->api->answerFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');

        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $form = $this->get(self::FORM)->assertOk();
        $this->post(self::SAVE, [...self::UNCHANGED, 'removePhoto' => '1', 'etag' => self::PERSON_TAG, 'photo' => UploadedFile::fake()->createWithContent('photo.png', self::PICTURE)])
            ->assertSessionHas('admin.done', 'Nothing was changed.');

        $this->assertStringContainsString('data-testid="editDetails">Edit</a>', $page);
        $form->assertSee('<fieldset class="mt-3 mb-0" disabled data-testid="photoGroup">', false)
            ->assertSee('data-testid="photoGroupNoPermission">'.NoPermission::WORDS.'</div>', false)
            ->assertDontSee('data-testid="photoGroupPicture"', false)->assertDontSee('name="removePhoto"', false);
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/photo'), 'The page reads the photo; the form does not.');
        $this->assertSame([], $this->api->callsTo('PUT', self::PERSON.'/photo'));
        $this->assertSame([], $this->api->callsTo('DELETE', self::PERSON.'/photo'));
    }

    public function test_edit_is_disabled_for_a_caller_who_may_change_no_group(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        self::assertControlDisabled($this->get(self::PAGE)->assertOk(), 'editDetails');
    }

    public function test_save_sends_the_fields_then_the_photo_then_the_private_photo_each_with_the_tag_before_it(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink, PermissionKey::MembersPrivatePhotoEdit);
        $this->api->answer('PATCH', self::PERSON, 200, self::person(self::OTHER, ['etag' => self::TAGS[0], 'displayName' => 'Sample Renamed']));
        $this->api->answer('PUT', self::PERSON.'/photo', 200, self::person(self::OTHER, ['etag' => self::TAGS[1], 'hasPhoto' => true]));
        $this->api->answer('PUT', self::PERSON.'/privatePhoto', 200, self::person(self::OTHER, ['etag' => self::TAGS[2], 'privatePhoto' => self::TAKEN]));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['hasPhoto' => true, 'privatePhoto' => self::TAKEN]));
        $this->api->answerFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');
        $this->api->answerFile('GET', self::PERSON.'/privatePhoto', self::PRIVATE_PICTURE, 'image/png', 'privatePhoto.png');

        $this->call('POST', self::SAVE, ['displayName' => 'Sample Renamed', 'drawn' => ['displayName' => 'Sample Person'], 'etag' => self::PERSON_TAG], [], [
            'photo' => UploadedFile::fake()->createWithContent('photo.png', self::PICTURE),
            'privatePhoto' => UploadedFile::fake()->createWithContent('private.png', self::PRIVATE_PICTURE),
        ], InPlace::fromModal('http://localhost'.self::PAGE))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::DETAILS))->assertOk()->getContent();

        $calls = array_values(array_filter($this->api->calls, static fn (array $call): bool => $call['method'] !== 'GET'));
        $this->assertSame([['PATCH', self::PERSON, self::PERSON_TAG], ['PUT', self::PERSON.'/photo', self::TAGS[0]], ['PUT', self::PERSON.'/privatePhoto', self::TAGS[1]]],
            array_map(static fn (array $call): array => [$call['method'], $call['path'], $call['headers']['If-Match'] ?? null], $calls));
        $this->assertTrue($calls[1]['body'] === self::PICTURE && $calls[2]['body'] === self::PRIVATE_PICTURE, 'Each file goes as it came.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">The details were saved.</div>', $html);
        $this->assertStringContainsString('data-testid="personPicture"', InPlace::part($html, 'personDetails'));
        $this->assertStringContainsString('data-testid="privatePhotoPicture"', InPlace::part($html, 'personPrivatePhoto'));
    }

    public function test_a_photo_alone_is_sent_only_when_chosen_and_says_what_was_done(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink, PermissionKey::MembersPrivatePhotoEdit);
        $this->api->answer('PUT', self::PERSON.'/privatePhoto', 200, self::person(self::OTHER, ['privatePhoto' => self::TAKEN]));

        $this->post(self::SAVE, [...self::UNCHANGED, 'etag' => self::PERSON_TAG])->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->post(self::SAVE, [...self::UNCHANGED, 'etag' => self::PERSON_TAG, 'privatePhoto' => UploadedFile::fake()->createWithContent('private.png', self::PRIVATE_PICTURE)])
            ->assertSessionHas('admin.done', 'The private photo was saved.');

        $this->assertSame([], $this->api->callsTo('PUT', self::PERSON.'/photo'));
        $this->assertSame([], $this->api->callsTo('DELETE', self::PERSON.'/photo'));
        $this->assertSame([self::PERSON_TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('PUT', self::PERSON.'/privatePhoto')));
    }

    public function test_the_tick_removes_the_photo_and_where_none_was_given_says_so_beside_it(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink);
        $this->api->answer('DELETE', self::PERSON.'/photo', 200, self::person(self::OTHER));
        $this->api->answer('DELETE', self::PERSON.'/photo', 404, self::refusal('notFound', 'There is no such photo.'));
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['hasPhoto' => true]));
        $this->api->answerFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');

        $this->post(self::SAVE, [...self::UNCHANGED, 'removePhoto' => '1', 'etag' => self::PERSON_TAG])->assertSessionHas('admin.done', 'The photo was removed.');
        $this->post(self::SAVE, [...self::UNCHANGED, 'removePhoto' => '1', 'etag' => self::PERSON_TAG])->assertRedirect('http://localhost'.self::FORM);
        $again = $this->get(self::FORM)->assertOk();

        $again->assertSee('<div class="invalid-feedback" id="details-photo-error">'.PersonPhotoInput::NO_UPLOAD.'</div>', false)
            ->assertDontSee('There is no such photo.')->assertSee('name="removePhoto" value="1" data-testid="removePhoto" checked', false);
        $this->assertSame([self::PERSON_TAG, self::PERSON_TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('DELETE', self::PERSON.'/photo')));
    }

    public function test_a_photo_chosen_with_its_removal_ticked_is_refused_before_anything_is_sent(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['hasPhoto' => true]));
        $this->api->answerFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');

        $this->post(self::SAVE, ['displayName' => 'Sample Renamed', 'drawn' => ['displayName' => 'Sample Person'], 'removePhoto' => '1', 'etag' => self::PERSON_TAG, 'photo' => UploadedFile::fake()->createWithContent('photo.png', self::PICTURE)])
            ->assertRedirect('http://localhost'.self::FORM);

        $this->get(self::FORM)->assertOk()->assertSee('<div class="invalid-feedback" id="details-photo-error">'.PersonPhotoInput::PHOTO_OR_REMOVE.'</div>', false)->assertSee('value="Sample Renamed"', false);
        $this->assertSame([], array_values(array_filter($this->api->calls, static fn (array $call): bool => $call['method'] !== 'GET')));
    }

    public function test_a_file_refused_with_nothing_saved_is_said_beside_its_field_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink, PermissionKey::MembersPrivatePhotoEdit);
        $this->api->answer('PUT', self::PERSON.'/photo', 422, self::refusal('fileRefused', 'That file is not a picture we can use.'));
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->post(self::SAVE, [...self::UNCHANGED, 'etag' => self::PERSON_TAG, 'photo' => UploadedFile::fake()->createWithContent('photo.png', 'not a picture'),
            'privatePhoto' => UploadedFile::fake()->createWithContent('private.png', self::PRIVATE_PICTURE)])->assertRedirect('http://localhost'.self::FORM);
        $again = $this->get(self::FORM)->assertOk();

        $again->assertSee('<div class="invalid-feedback" id="details-photo-error">That file is not a picture we can use.</div>', false)
            ->assertSee('<div class="invalid-feedback" id="details-privatePhoto-error">'.PersonPhotoInput::PRIVATE_PHOTO_AGAIN.'</div>', false)
            ->assertDontSee('data-testid="othersSaved"', false)->assertDontSee('data-mh-modal-refusal', false);
        $this->assertSame([], $this->api->callsTo('PUT', self::PERSON.'/privatePhoto'), 'The private photo is not sent after the photo is refused.');
    }

    public function test_a_file_refused_after_the_other_changes_saved_draws_the_form_from_the_person_as_they_stand(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink, PermissionKey::MembersPrivatePhotoEdit);
        $this->api->answer('PATCH', self::PERSON, 200, self::person(self::OTHER, ['etag' => self::TAGS[0], 'displayName' => 'Sample Renamed']));
        $this->api->answer('PUT', self::PERSON.'/photo', 200, self::person(self::OTHER, ['etag' => self::TAGS[1], 'displayName' => 'Sample Renamed', 'hasPhoto' => true]));
        $this->api->answer('PUT', self::PERSON.'/privatePhoto', 422, self::refusal('fileRefused', 'That picture is too large.'));
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['etag' => self::TAGS[1], 'displayName' => 'Sample Renamed', 'hasPhoto' => true]));
        $this->api->answerFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');

        $this->post(self::SAVE, ['displayName' => 'Sample Renamed', 'drawn' => ['displayName' => 'Sample Person'], 'etag' => self::PERSON_TAG, 'photo' => UploadedFile::fake()->createWithContent('photo.png', self::PICTURE),
            'privatePhoto' => UploadedFile::fake()->createWithContent('private.png', 'too large')])->assertRedirect('http://localhost'.self::FORM);
        $again = $this->get(self::FORM)->assertOk();

        $again->assertSee('data-testid="othersSaved">'.SeveralCallSave::OTHERS_SAVED.'</div>', false)
            ->assertSee('<div class="invalid-feedback" id="details-privatePhoto-error">That picture is too large.</div>', false)
            ->assertSee('<input type="hidden" name="etag" value="'.e(self::TAGS[1]).'">', false)
            ->assertSee('name="drawn[displayName]" value="Sample Renamed"', false);
        $this->assertSame([self::TAGS[1]], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('PUT', self::PERSON.'/privatePhoto')));
    }

    public function test_a_photo_chosen_before_the_second_factor_dialog_is_asked_for_again_beside_its_field_once_the_rest_saved(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink, PermissionKey::MembersPrivatePhotoEdit);
        $this->api->answer('PATCH', self::PERSON, 403, self::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->answer('PATCH', self::PERSON, 200, self::person(self::OTHER, ['etag' => self::TAGS[0], 'displayName' => 'Sample Renamed']));
        $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainAnswers', 204, null);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['etag' => self::TAGS[0], 'displayName' => 'Sample Renamed']));

        $this->from(self::FORM)->call('POST', self::SAVE, ['displayName' => 'Sample Renamed', 'drawn' => ['displayName' => 'Sample Person'], 'etag' => self::PERSON_TAG], [], [
            'photo' => UploadedFile::fake()->createWithContent('photo.png', self::PICTURE),
            'privatePhoto' => UploadedFile::fake()->createWithContent('private.png', self::PRIVATE_PICTURE),
        ])->assertRedirect(self::FORM);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog);
        $resumed = $this->from(self::FORM)->post(self::SAVE, [Reauthentications::STATE_FIELD => $dialog['state'], Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        $resumed->assertRedirect('http://localhost'.self::FORM);
        $this->assertCount(2, $this->api->callsTo('PATCH', self::PERSON), 'The fields go again once the dialog is answered.');
        $this->assertSame([], [...$this->api->callsTo('PUT', self::PERSON.'/photo'), ...$this->api->callsTo('PUT', self::PERSON.'/privatePhoto')], 'No file waits through the dialog, so none is sent.');
        $this->get(self::FORM)->assertOk()
            ->assertSee('data-testid="othersSaved">'.SeveralCallSave::SOME_SAVED.'</div>', false)
            ->assertSee('<div class="invalid-feedback" id="details-photo-error">'.PersonPhotoInput::PHOTO_AGAIN.'</div>', false)
            ->assertSee('<div class="invalid-feedback" id="details-privatePhoto-error">'.PersonPhotoInput::PRIVATE_PHOTO_AGAIN.'</div>', false)
            ->assertSee('name="drawn[displayName]" value="Sample Renamed"', false);
    }

    public function test_the_last_call_refused_after_an_earlier_one_saved_with_a_photo_still_to_come_says_some_changes_were_saved(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink, PermissionKey::MembersDateOfBirthEdit, PermissionKey::MembersLegalNameEdit, PermissionKey::MembersDateOfBirthView);
        $this->api->answer('PUT', self::PERSON.'/legalName', 200, self::person(self::OTHER, ['etag' => self::TAGS[0], 'legalName' => 'Right Name']));
        $this->api->answer('PUT', self::PERSON.'/dateOfBirth', 400, self::refusal('malformed', 'Some of what was entered needs another look.', ['dateOfBirth' => 'A date of birth is in the past.']));
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['etag' => self::TAGS[0], 'legalName' => 'Right Name']));
        $drawn = ['legalName' => 'Sample Person', 'dateOfBirth' => '2000-01-02'];

        $this->call('POST', self::SAVE, [...$drawn, 'legalName' => 'Right Name', 'dateOfBirth' => self::on('+1 year'), 'drawn' => $drawn, 'etag' => self::PERSON_TAG], [], [
            'photo' => UploadedFile::fake()->createWithContent('photo.png', self::PICTURE),
        ])->assertRedirect('http://localhost'.self::FORM);

        $this->assertSame([], $this->api->callsTo('PUT', self::PERSON.'/photo'));
        $this->get(self::FORM)->assertOk()
            ->assertSee('data-testid="othersSaved">'.SeveralCallSave::SOME_SAVED.'</div>', false)
            ->assertSee('<div class="invalid-feedback" id="details-photo-error">'.PersonPhotoInput::PHOTO_AGAIN.'</div>', false);
    }

    public function test_the_old_presses_routes_are_gone(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink, PermissionKey::MembersPrivatePhotoEdit);

        foreach (['admin.people.photo.edit', 'admin.people.photo.set', 'admin.people.photo.remove', 'admin.people.privatePhoto.edit', 'admin.people.privatePhoto.set'] as $name) {
            $this->assertFalse(Route::has($name), $name.' is gone.');
        }
        $this->get(self::PAGE.'/photo/edit')->assertNotFound();
        $this->get(self::PAGE.'/privatePhoto/edit')->assertNotFound();
        $this->call('PUT', self::PAGE.'/photo', ['etag' => self::PERSON_TAG], [], ['photo' => UploadedFile::fake()->createWithContent('photo.png', self::PICTURE)]);
        $this->call('PUT', self::PAGE.'/privatePhoto', ['etag' => self::PERSON_TAG], [], ['photo' => UploadedFile::fake()->createWithContent('photo.png', self::PICTURE)]);
        $this->delete(self::PAGE.'/photo', ['etag' => self::PERSON_TAG]);

        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }
}
