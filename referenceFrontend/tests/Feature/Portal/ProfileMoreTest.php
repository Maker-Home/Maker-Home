<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Profile\ShowProfile;
use App\Http\Middleware\AnswerModal;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The profile's photo and the organization's own fields (docs/design.md MEM-13, DIR-1), with the client
 * faked: the profile draws the photo into the page, or offers to add one, and the values on record; the
 * photo is sent as the bytes chosen and removed, and its form offers the device's camera, which fills the
 * one field; a picture from Gravatar says so, with nothing to remove, and the box Use my Gravatar, drawn
 * where the organization looks pictures up, saves the person's choice; and the fields' form starts from the values on record,
 * leaves out the fields admins keep, and sends every value, an empty one cleared; each press, and each
 * modal's save, redrawing its card in place; and the person's own picture, at an address that names
 * nobody, for the account mark.
 */
final class ProfileMoreTest extends PortalTestCase
{
    /** A picture's bytes: the eight bytes that begin every PNG, and a little more. */
    private const string PICTURE = "\x89PNG\r\n\x1a\nsamplePictureBytes";

    /** The private photo, as the member's record says it was taken. */
    private const array PRIVATE_PHOTO = ['takenAt' => A::MOMENT, 'takenBy' => null];

    /**
     * The member's path at the API.
     */
    private function person(): string
    {
        return '/api/v1/people/'.$this->personId;
    }

    public function test_the_own_photo_address_gives_the_signed_in_persons_picture_kept_by_no_shared_cache(): void
    {
        $this->signInAsMember(token: ['hasPhoto' => true, 'photoKeptAt' => A::MOMENT]);
        $this->api->answerFile('GET', $this->person().'/photo', self::PICTURE, 'image/png', 'photo.png');

        $answer = $this->get('/portal/profile/photo?v=0123456789abcdef')->assertOk();

        $this->assertSame(self::PICTURE, $answer->getContent());
        $this->assertSame('image/png', $answer->headers->get('Content-Type'));
        $this->assertStringContainsString('private', (string) $answer->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/photo'));
    }

    public function test_the_own_photo_address_refuses_a_visitor_and_asks_nothing(): void
    {
        $this->get('/portal/profile/photo')->assertRedirect('http://localhost/signIn?returnTo=%2Fportal%2Fprofile%2Fphoto');

        $this->assertSame([], $this->api->calls);
    }

    public function test_the_profile_draws_the_photo_into_the_page_with_change_and_remove(): void
    {
        $this->signInAsMember(['hasPhoto' => true, 'nameFields' => [['fieldKey' => 'skills', 'name' => 'Skills', 'value' => 'Welding']]]);
        $this->api->answerFile('GET', $this->person().'/photo', self::PICTURE, 'image/png', 'photo.png');

        $page = $this->get('/portal/profile');

        self::assertPortalPage($page);
        $page->assertSee('src="data:image/png;base64,'.base64_encode(self::PICTURE).'"', false)->assertSee('Change the photo')->assertSee('Remove the photo')
            ->assertSeeText('Skills')->assertSeeText('Welding');
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/photo'));
    }

    public function test_under_their_own_photo_the_profile_draws_the_private_photo_with_nothing_to_press(): void
    {
        $this->signInAsMember(['hasPhoto' => true, 'privatePhoto' => self::PRIVATE_PHOTO]);
        $this->api->answerFile('GET', $this->person().'/photo', self::PICTURE, 'image/png', 'photo.png');
        $this->api->answerFile('GET', $this->person().'/privatePhoto', self::PICTURE.'2', 'image/jpeg', 'privatePhoto.jpg');

        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();

        $this->assertSame(1, preg_match('#<figure class="mt-3 mb-0" data-testid="privatePhoto">(.*?)</figure>#s', $html, $found), 'The private photo is drawn.');
        $figure = $found[1] ?? '';
        $this->assertStringContainsString('Private photo', $figure);
        $this->assertStringContainsString('src="data:image/jpeg;base64,'.base64_encode(self::PICTURE.'2').'"', $figure);
        $this->assertStringNotContainsString('<a ', $figure);
        $this->assertStringNotContainsString('<button', $figure);
        $this->assertLessThan(strpos($html, 'data-testid="privatePhoto"'), strpos($html, 'data-testid="ownPhoto"'), 'It is under their own photo.');
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/privatePhoto'));
    }

    public function test_with_no_private_photo_the_profile_draws_none_and_asks_for_none(): void
    {
        $this->signInAsMember();

        $page = $this->get('/portal/profile')->assertOk();

        $page->assertDontSee('data-testid="privatePhoto"', false)->assertDontSee('Private photo');
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/privatePhoto'), 'The record says there is none, so none is asked for.');
    }

    public function test_with_no_photo_the_profile_offers_to_add_one_and_asks_for_none(): void
    {
        $this->signInAsMember();

        $this->get('/portal/profile')->assertOk()->assertSee('data-testid="noPhoto"', false)->assertSee('Add a photo')->assertSee('Add details');
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/photo'), 'The record says there is none, so none is asked for.');
    }

    public function test_a_photo_read_the_server_refuses_says_so_even_where_it_is_not_found(): void
    {
        $this->signInAsMember(['hasPhoto' => true]);
        $this->api->answer('GET', $this->person().'/photo', 429, A::refusal('overLimit', 'Too many requests just now. Try again in a minute.'));
        $this->api->answer('GET', $this->person().'/photo', 404, A::refusal('notFound', 'There is no such photo.'));

        $this->get('/portal/profile')->assertOk()->assertSeeText('Too many requests just now. Try again in a minute.')->assertDontSee('Add a photo');
        $this->get('/portal/profile')->assertOk()->assertSeeText('There is no such photo.')->assertDontSee('Add a photo');
    }

    public function test_an_private_photo_read_the_server_refuses_says_so_once(): void
    {
        $this->signInAsMember(['privatePhoto' => self::PRIVATE_PHOTO]);
        $this->api->answer('GET', $this->person().'/privatePhoto', 404, A::refusal('notFound', 'There is no such photo.'));

        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'There is no such photo.'));
        $this->assertStringNotContainsString('data-testid="privatePhoto"', $html);
    }

    public function test_the_photo_form_sends_a_file_and_the_bytes_chosen_go_to_the_api(): void
    {
        $this->signInAsMember();

        $this->get('/portal/profile/photo/edit')->assertOk()->assertSee('enctype="multipart/form-data"', false)->assertSee('Save the photo');

        $this->api->answer('PUT', $this->person().'/photo', 200, self::personAnswer($this->personId, ['hasPhoto' => true]));
        $this->put('/portal/profile/photo', ['photo' => UploadedFile::fake()->createWithContent('me.png', self::PICTURE), 'etag' => self::MEMBER_TAG])->assertRedirect('/portal/profile');

        $this->assertSame(self::PICTURE, $this->api->callsTo('PUT', $this->person().'/photo')[0]['body']);
    }

    public function test_a_photo_saved_from_the_modal_closes_it_and_redraws_the_photos_card(): void
    {
        $this->signInAsMember();
        $this->assertStringContainsString('data-mh-modal data-mh-target="'.ShowProfile::PHOTO.'">Add a photo</a>', (string) $this->get('/portal/profile')->getContent());
        $this->api->answer('PUT', $this->person().'/photo', 200, self::personAnswer($this->personId, ['hasPhoto' => true]));

        $this->call('PUT', '/portal/profile/photo', ['etag' => self::MEMBER_TAG], [], ['photo' => UploadedFile::fake()->createWithContent('me.png', self::PICTURE)], InPlace::fromModal(url('/portal/profile')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/profile'));
        $this->drawAfresh();
        $this->signInAsMember(['hasPhoto' => true]);
        $this->api->answerFile('GET', $this->person().'/photo', self::PICTURE, 'image/png', 'photo.png');
        $html = (string) $this->get('/portal/profile', InPlace::read(ShowProfile::PHOTO))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="ownPhoto"', InPlace::part($html, ShowProfile::PHOTO));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Your photo was saved.</div>', $html);
    }

    public function test_the_photo_form_offers_the_camera_hidden_until_its_script_shows_it_and_the_picture_goes_into_the_one_field(): void
    {
        $this->signInAsMember();

        $html = (string) $this->get('/portal/profile/photo/edit')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<script src="/assets/camera\.js\?v=\d+" defer></script>#', $html);
        $this->assertSame(1, preg_match('#<div class="mt-3" data-mh-camera="photo-file" data-testid="photoCamera" hidden>(.*?)<p class="form-hint mb-0" data-mh-camera-status#s', $html, $found), 'The camera\'s part is drawn hidden and names the field it fills.');
        $camera = $found[1] ?? '';
        $this->assertStringContainsString('id="photo-file" name="photo"', $html, 'The picture taken goes into the field a chosen file goes into.');
        $this->assertSame(1, preg_match_all('#<input type="file"[^>]* name="#', $this->part($html)), 'The form sends one file field, and the camera\'s own field has no name.');
        $this->assertStringContainsString('capture="user"', $camera, 'On a phone the camera opens through a file field that asks for it.');
        foreach (['>Take a picture</button>', '<video ', '>Capture</button>', '>Cancel</button>', '<canvas ', '>Retake</button>'] as $part) {
            $this->assertStringContainsString($part, $camera);
        }
        $this->assertDoesNotMatchRegularExpression('# style=|<script>|<style#', $this->part($html));
    }

    public function test_the_profile_loads_the_camera_for_the_photo_form_in_its_modal(): void
    {
        $this->signInAsMember();

        $this->assertMatchesRegularExpression('#<script src="/assets/camera\.js\?v=\d+" defer></script>#', (string) $this->get('/portal/profile')->assertOk()->getContent());
    }

    public function test_a_photo_form_sent_with_no_picture_is_refused_here_and_asks_nothing(): void
    {
        $this->signInAsMember();

        $this->put('/portal/profile/photo', ['etag' => self::MEMBER_TAG])->assertRedirect('/portal/profile/photo/edit');

        $this->assertSame([], $this->api->callsTo('PUT', $this->person().'/photo'));
        $this->get('/portal/profile/photo/edit')->assertSeeText('Choose a picture to use as your photo.');
    }

    public function test_a_file_the_server_refuses_is_shown_in_its_words(): void
    {
        $this->signInAsMember();
        $this->api->answer('PUT', $this->person().'/photo', 422, A::refusal('fileRefused', 'That file is not a picture we can use.'));

        $this->put('/portal/profile/photo', ['photo' => UploadedFile::fake()->createWithContent('me.png', 'not a picture'), 'etag' => self::MEMBER_TAG])->assertRedirect('/portal/profile/photo/edit');

        $this->get('/portal/profile/photo/edit')->assertSeeText('That file is not a picture we can use.');
    }

    public function test_removing_the_photo_says_so(): void
    {
        $this->signInAsMember();
        $this->api->answer('DELETE', $this->person().'/photo', 200, self::personAnswer($this->personId));

        $this->delete('/portal/profile/photo', ['etag' => self::MEMBER_TAG])->assertRedirect('/portal/profile');

        $this->assertCount(1, $this->api->callsTo('DELETE', $this->person().'/photo'));
        $this->get('/portal/profile')->assertSeeText('Your photo was removed.');
    }

    public function test_remove_the_photo_acts_in_place_redrawing_the_photos_card_and_saying_so(): void
    {
        $this->signInAsMember();
        $this->api->answer('DELETE', $this->person().'/photo', 200, self::personAnswer($this->personId));

        $this->call('DELETE', '/portal/profile/photo', ['etag' => self::MEMBER_TAG], [], [], InPlace::pressed(ShowProfile::PHOTO, url('/portal/profile')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/profile'));
        $html = (string) $this->get('/portal/profile', InPlace::read(ShowProfile::PHOTO))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="noPhoto"', InPlace::part($html, ShowProfile::PHOTO));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Your photo was removed.</div>', $html);
    }

    public function test_a_picture_from_gravatar_says_so_and_offers_to_add_a_photo_with_nothing_to_remove(): void
    {
        $this->signInAsMember(['hasPhoto' => true, 'photoSource' => 'gravatar']);
        $this->api->answerFile('GET', $this->person().'/photo', self::PICTURE, 'image/png', 'photo.png');

        $card = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), ShowProfile::PHOTO);

        $this->assertStringContainsString('src="data:image/png;base64,'.base64_encode(self::PICTURE).'"', $card);
        $this->assertStringContainsString('data-testid="photoFromGravatar">From Gravatar</p>', $card);
        $this->assertStringContainsString('data-testid="addPhoto">Add a photo</a>', $card);
        $this->assertStringNotContainsString('Change the photo', $card);
        $this->assertStringNotContainsString('Remove the photo', $card);
    }

    public function test_where_the_organization_looks_up_gravatars_the_box_is_ticked_as_the_record_has_it(): void
    {
        $this->signInAsMember(['useGravatar' => true]);
        $ticked = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), ShowProfile::PHOTO);
        $this->drawAfresh();
        $this->signInAsMember(['useGravatar' => false]);
        $clear = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), ShowProfile::PHOTO);

        $this->assertStringContainsString('Use my Gravatar', $ticked);
        $this->assertStringContainsString('When you have no photo here, your picture is looked up from Gravatar by your email address.', $ticked);
        $this->assertMatchesRegularExpression('#<input [^>]*name="useGravatar" value="1"[^>]* checked#', $ticked);
        $this->assertStringContainsString('name="useGravatar"', $clear);
        $this->assertDoesNotMatchRegularExpression('#<input [^>]*name="useGravatar" value="1"[^>]* checked#', $clear);
    }

    public function test_where_the_organization_looks_up_no_gravatars_the_box_is_not_drawn(): void
    {
        $this->api->answer('GET', '/api/v1/organization', 200, ['gravatarEnabled' => false] + A::organization('UTC'));
        $this->signInAsMember(['useGravatar' => true]);

        $this->get('/portal/profile')->assertOk()->assertDontSee('Use my Gravatar')->assertDontSee('data-testid="gravatarForm"', false);
    }

    public function test_the_box_saves_in_place_by_changing_the_person_and_redraws_the_photos_card(): void
    {
        $this->signInAsMember(['useGravatar' => true]);
        $this->api->answer('PATCH', $this->person(), 200, self::personAnswer($this->personId, ['useGravatar' => false]));

        $this->call('PUT', '/portal/profile/gravatar', ['etag' => self::MEMBER_TAG], [], [], InPlace::pressed(ShowProfile::PHOTO, url('/portal/profile')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/profile'));
        $sent = $this->api->callsTo('PATCH', $this->person())[0] ?? [];
        $this->drawAfresh();
        $this->signInAsMember(['useGravatar' => false]);
        $html = (string) $this->get('/portal/profile', InPlace::read(ShowProfile::PHOTO))->assertOk()->getContent();

        $this->assertSame(['useGravatar' => false], $sent['body'] ?? null);
        $this->assertSame(self::MEMBER_TAG, $sent['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Your Gravatar is no longer used.</div>', $html);
    }

    public function test_a_refused_choice_of_the_box_is_said_in_the_card_and_the_box_is_drawn_as_the_record_has_it(): void
    {
        $this->signInAsMember(['useGravatar' => false]);
        $this->api->answer('PATCH', $this->person(), 412, A::refusal('changedSinceRead', 'Your details changed since this page was opened. Open it again, then save.'));

        $this->put('/portal/profile/gravatar', ['useGravatar' => '1', 'etag' => self::MEMBER_TAG])->assertRedirect('/portal/profile');
        $this->assertSame(['useGravatar' => true], $this->api->callsTo('PATCH', $this->person())[0]['body'] ?? null);
        $this->drawAfresh();
        $this->signInAsMember(['useGravatar' => false]);
        $card = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), ShowProfile::PHOTO);

        $this->assertStringContainsString('Your details changed since this page was opened.', $card);
        $this->assertDoesNotMatchRegularExpression('#<input [^>]*name="useGravatar" value="1"[^>]* checked#', $card);
    }

    public function test_the_fields_form_starts_from_the_values_on_record_and_leaves_out_the_admins_fields(): void
    {
        $this->signInAsMember(['profileFields' => [['fieldKey' => 'shirt', 'name' => 'Shirt size', 'value' => 'M']]]);
        $field = static fn (string $key, string $name, string $visibility): array => ['key' => $key, 'etag' => '"r4d7533d3649fbad0b8bd13d119433cab"', 'name' => $name, 'visibility' => $visibility, 'inDirectory' => false, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
        $this->api->answer('GET', '/api/v1/profileFields', 200, A::list([$field('skills', 'Skills', 'name'), $field('shirt', 'Shirt size', 'profile'), $field('notes', 'Admin notes', 'admin')]));

        $form = $this->get('/portal/profile/fields/edit');

        $form->assertOk()->assertSee('data-mh-modal-body', false)->assertSeeText('Skills')->assertSeeText('Shirt size')->assertDontSeeText('Admin notes')
            ->assertSee('name="values[shirt]"', false)->assertSee('value="M"', false);
    }

    public function test_with_no_field_to_fill_in_the_form_says_so(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/profileFields', 200, A::list([]));

        $this->get('/portal/profile/fields/edit')->assertOk()->assertSee('data-testid="profileFieldsNone"', false)->assertDontSee('Save the details');
    }

    public function test_saving_the_fields_sends_every_value_and_an_empty_one_clears_it(): void
    {
        $this->signInAsMember();
        $this->api->answer('PUT', $this->person().'/profileFields', 200, self::personAnswer($this->personId, ['nameFields' => [], 'profileFields' => []]));

        $this->put('/portal/profile/fields', ['values' => ['skills' => ' Welding ', 'shirt' => ''], 'etag' => self::MEMBER_TAG])->assertRedirect('/portal/profile');

        $this->assertSame(['values' => [['fieldKey' => 'skills', 'value' => 'Welding'], ['fieldKey' => 'shirt', 'value' => null]]],
            $this->api->callsTo('PUT', $this->person().'/profileFields')[0]['body']);
    }

    public function test_the_fields_saved_from_the_modal_close_it_and_redraw_their_card(): void
    {
        $this->signInAsMember();
        $this->api->answer('PUT', $this->person().'/profileFields', 200, self::personAnswer($this->personId, ['nameFields' => [], 'profileFields' => []]));

        $this->call('PUT', '/portal/profile/fields', ['values' => ['skills' => 'Welding'], 'etag' => self::MEMBER_TAG], [], [], InPlace::fromModal(url('/portal/profile')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/profile'));
        $this->drawAfresh();
        $this->signInAsMember(['etag' => '"r6a6a6a6a6a6a6a6a6a6a6a6a6a6a6a6a"', 'hasPhoto' => true, 'nameFields' => [['fieldKey' => 'skills', 'name' => 'Skills', 'value' => 'Welding']]]);
        $this->api->answerFile('GET', $this->person().'/photo', self::PICTURE, 'image/png', 'photo.png');
        $html = (string) $this->get('/portal/profile', InPlace::read(ShowProfile::FIELDS))->assertOk()->getContent();

        $this->assertSame(self::MEMBER_TAG, $this->api->callsTo('PUT', $this->person().'/profileFields')[0]['headers']['If-Match'] ?? null, 'The fields go with the tag their form was drawn with.');
        $this->assertStringContainsString('Welding', InPlace::part($html, 'profileFields'));
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e('"r6a6a6a6a6a6a6a6a6a6a6a6a6a6a6a6a"').'">', InPlace::part($html, 'profilePhoto'),
            'The photo\'s card is drawn again with the tag the save left, so Remove the photo sends it.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Your details were saved.</div>', $html);
    }

    public function test_refused_fields_go_back_to_the_form_with_what_was_typed(): void
    {
        $this->signInAsMember();
        $this->api->answer('PUT', $this->person().'/profileFields', 400, A::refusal('malformed', 'That field is not one you can fill in.'));

        $this->put('/portal/profile/fields', ['values' => ['skills' => 'Typed here'], 'etag' => self::MEMBER_TAG])->assertRedirect('/portal/profile/fields/edit');

        $field = ['key' => 'skills', 'etag' => '"r77b0b368c27f53cf0e5e3ceea97436be"', 'name' => 'Skills', 'visibility' => 'name', 'inDirectory' => false, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
        $this->api->answer('GET', '/api/v1/profileFields', 200, A::list([$field]));
        $this->get('/portal/profile/fields/edit')->assertSeeText('That field is not one you can fill in.')->assertSee('value="Typed here"', false);
    }

    /**
     * The form of the page, from its opening tag to its closing one.
     *
     * @param  string  $html  The page.
     */
    private function part(string $html): string
    {
        $this->assertSame(1, preg_match('#<form class="mh-modal__form".*?</form>#s', $html, $form));

        return $form[0] ?? '';
    }
}
