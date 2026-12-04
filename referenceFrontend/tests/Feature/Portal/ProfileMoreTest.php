<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Profile\ShowProfile;
use App\Http\Middleware\AnswerModal;
use App\Support\Admin\SeveralCallSave;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The profile's photo and the organization's own fields (docs/design.md MEM-13, DIR-1), with the client
 * faked: the profile, which is its form, holds the photo, which its one Save sends after the details, as the bytes
 * chosen or removed, and offers the device's camera, which fills the one field; Remove my photo is offered
 * wherever the person has a picture, and a removal that finds no photo they gave, their picture being their
 * Gravatar, saves as done; the box Use my Gravatar, drawn where the organization looks pictures up, goes with
 * the details; the same form holds More about you, the organization's own fields, from the values on record
 * and without the fields admins keep, which its one Save sends after the details and before the photo,
 * every value, an empty one cleared, and a refusal of which says what was saved and keeps what was typed;
 * the private photo is drawn to look at, never sent; and the
 * person's own picture, at an address that names nobody, for the account mark.
 */
final class ProfileMoreTest extends PortalTestCase
{
    /** A picture's bytes: the eight bytes that begin every PNG, and a little more. */
    private const string PICTURE = "\x89PNG\r\n\x1a\nsamplePictureBytes";

    /** The member's version tag once a change of their details is saved. */
    private const string SAVED_TAG = '"r6a6a6a6a6a6a6a6a6a6a6a6a6a6a6a6a"';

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
        $this->assertSame('immutable, max-age=31536000, private', $answer->headers->get('Cache-Control'), 'Kept a year by the person\'s own browser, by no shared cache.');
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/photo'));
    }

    public function test_the_own_photo_address_refuses_a_visitor_and_asks_nothing(): void
    {
        $this->get('/portal/profile/photo')->assertRedirect('http://localhost/signIn?returnTo=%2Fportal%2Fprofile%2Fphoto');

        $this->assertSame([], $this->api->calls);
    }

    public function test_the_profile_draws_the_photo_into_its_form_and_the_values_on_record_into_their_fields(): void
    {
        $this->signInAsMember(['hasPhoto' => true, 'profileFields' => [['fieldKey' => 'skills', 'name' => 'Skills', 'type' => 'text', 'value' => 'Welding']]]);
        $this->api->answerFile('GET', $this->person().'/photo', self::PICTURE, 'image/png', 'photo.png');
        $this->answerFields();

        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();

        $this->assertStringContainsString('class="mh-form-photo" src="data:image/png;base64,'.base64_encode(self::PICTURE).'"', $this->photoGroup($html));
        $this->assertMatchesRegularExpression('#name="values\[skills\]\[value\]" value="Welding"#', $this->moreGroup($html));
        $this->assertStringNotContainsString('profileFieldValue', $html, 'No read-only copy of the values stands beside the form.');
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
        $this->assertStringContainsString('data-testid="privatePhoto"', $this->photoGroup($html), 'It is in the card of the photo.');
        $this->assertStringNotContainsString('<input', $figure, 'Nothing sets it here.');
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/privatePhoto'));
    }

    public function test_with_no_private_photo_the_profile_draws_none_and_asks_for_none(): void
    {
        $this->signInAsMember();

        $page = $this->get('/portal/profile')->assertOk();

        $page->assertDontSee('data-testid="privatePhoto"', false)->assertDontSee('Private photo');
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/privatePhoto'), 'The record says there is none, so none is asked for.');
    }

    public function test_with_no_photo_the_profile_says_so_and_asks_for_none(): void
    {
        $this->signInAsMember();

        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();
        $group = $this->photoGroup($html);

        $this->assertStringContainsString('data-testid="formNoPhoto">No photo.</p>', $group);
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/photo'), 'The record says there is none, so none is asked for.');
    }

    public function test_a_photo_read_the_server_refuses_says_so_even_where_it_is_not_found(): void
    {
        $this->signInAsMember(['hasPhoto' => true]);
        $this->api->answer('GET', $this->person().'/photo', 429, A::refusal('overLimit', 'Too many requests just now. Try again in a minute.'));
        $this->api->answer('GET', $this->person().'/photo', 404, A::refusal('notFound', 'There is no such photo.'));

        $this->get('/portal/profile')->assertOk()->assertSeeText('Too many requests just now. Try again in a minute.')->assertDontSee('No photo.');
        $this->get('/portal/profile')->assertOk()->assertSeeText('There is no such photo.')->assertDontSee('No photo.');
    }

    public function test_an_private_photo_read_the_server_refuses_says_so_once(): void
    {
        $this->signInAsMember(['privatePhoto' => self::PRIVATE_PHOTO]);
        $this->api->answer('GET', $this->person().'/privatePhoto', 404, A::refusal('notFound', 'There is no such photo.'));

        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'There is no such photo.'));
        $this->assertStringNotContainsString('data-testid="privatePhoto"', $html);
    }

    public function test_the_edit_form_holds_the_photo_with_no_photo_and_the_gravatar_box(): void
    {
        $this->signInAsMember(['useGravatar' => true]);

        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();
        $group = $this->photoGroup($html);

        $this->assertStringContainsString('enctype="multipart/form-data"', $this->part($html), 'The form is sent as a file form.');
        $this->assertStringContainsString('<h3 class="card-title" id="photoTitle">Photo</h3>', $group);
        $this->assertStringContainsString('data-testid="formNoPhoto">No photo.</p>', $group);
        $this->assertStringContainsString('id="details-photo" name="photo"', $group);
        $this->assertStringNotContainsString('Remove my photo', $group, 'With no photo there is nothing to remove.');
        $this->assertStringContainsString('Use my Gravatar', $group);
        $this->assertStringContainsString('When you have no photo here, your picture is looked up from Gravatar by your email address.', $group);
        $this->assertMatchesRegularExpression('#<input [^>]*name="useGravatar" value="1"[^>]* checked#', $group);
        $this->assertLessThan(strpos($html, 'data-testid="photoGroup"'), strpos($html, 'name="emergencyContact[name]"'), 'The photo comes after the details.');
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/photo'));
    }

    public function test_the_edit_form_draws_the_picture_small_with_remove_offered(): void
    {
        $this->signInAsMember(['hasPhoto' => true, 'useGravatar' => false]);
        $this->api->answerFile('GET', $this->person().'/photo', self::PICTURE, 'image/png', 'photo.png');

        $group = $this->photoGroup((string) $this->get('/portal/profile')->assertOk()->getContent());

        $this->assertStringContainsString('class="mh-form-photo" src="data:image/png;base64,'.base64_encode(self::PICTURE).'"', $group);
        $this->assertStringContainsString('name="removePhoto" value="1"', $group);
        $this->assertStringContainsString('Remove my photo', $group);
        $this->assertDoesNotMatchRegularExpression('#<input [^>]*name="useGravatar" value="1"[^>]* checked#', $group);
    }

    public function test_where_the_organization_looks_up_no_gravatars_the_edit_form_draws_no_box(): void
    {
        $this->api->answer('GET', '/api/v1/organization', 200, ['gravatarEnabled' => false, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization'] + A::organization('UTC'));
        $this->signInAsMember(['useGravatar' => true]);

        $group = $this->photoGroup((string) $this->get('/portal/profile')->assertOk()->getContent());

        $this->assertStringNotContainsString('Use my Gravatar', $group);
        $this->assertStringNotContainsString('useGravatar', $group);
    }

    public function test_the_edit_form_offers_the_camera_hidden_until_its_script_shows_it_and_the_picture_goes_into_the_one_field(): void
    {
        $this->signInAsMember();

        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<script src="/assets/camera\.js\?v=\d+" defer></script>#', $html);
        $this->assertSame(1, preg_match('#<div class="mt-3" data-mh-camera="details-photo" data-testid="photoCamera" hidden>(.*?)<p class="form-hint mb-0" data-mh-camera-status#s', $html, $found), 'The camera\'s part is drawn hidden and names the field it fills.');
        $this->assertSame(1, preg_match_all('#<input type="file"[^>]* name="#', $this->part($html)), 'The form sends one file field, and the camera\'s own field has no name.');
        $this->assertStringContainsString('>Take a picture</button>', $found[1] ?? '');
        $this->assertDoesNotMatchRegularExpression('# style=|<script>|<style#', $this->part($html));
    }

    public function test_one_save_sends_the_details_with_use_gravatar_then_the_photo_chosen(): void
    {
        $this->signInAsMember(['useGravatar' => true]);
        $sent = self::sentAsDrawn((string) $this->get('/portal/profile')->getContent(), 'profileForm');
        $this->api->answer('PATCH', $this->person(), 200, self::personAnswer($this->personId, ['etag' => self::SAVED_TAG, 'useGravatar' => false]));
        $this->api->answer('PUT', $this->person().'/photo', 200, self::personAnswer($this->personId, ['hasPhoto' => true]));
        unset($sent['useGravatar']);

        $this->call('PATCH', '/portal/profile', ['removePhoto' => '1'] + $sent, [],
            ['photo' => UploadedFile::fake()->createWithContent('me.png', self::PICTURE)], InPlace::pressed(ShowProfile::DETAILS, url('/portal/profile')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/profile'));

        $changed = $this->api->callsTo('PATCH', $this->person())[0] ?? [];
        $this->assertFalse($changed['body']['useGravatar'] ?? null, 'The box left clear is sent with the details.');
        $this->assertSame(self::MEMBER_TAG, $changed['headers']['If-Match'] ?? null);
        $photo = $this->api->callsTo('PUT', $this->person().'/photo');
        $this->assertCount(1, $photo);
        $this->assertSame(self::PICTURE, $photo[0]['body']);
        $this->assertSame(self::SAVED_TAG, $photo[0]['headers']['If-Match'] ?? null, 'The photo goes with the tag the change answered.');
        $this->assertSame([], $this->api->callsTo('DELETE', $this->person().'/photo'), 'A new photo wins over Remove my photo.');
    }

    public function test_remove_ticked_alone_removes_the_photo_with_the_forms_tag_and_redraws_the_form(): void
    {
        $this->signInAsMember(['hasPhoto' => true]);
        $this->api->answerFile('GET', $this->person().'/photo', self::PICTURE, 'image/png', 'photo.png');
        $sent = self::sentAsDrawn((string) $this->get('/portal/profile')->getContent(), 'profileForm');
        $this->api->answer('DELETE', $this->person().'/photo', 200, self::personAnswer($this->personId));

        $this->call('PATCH', '/portal/profile', ['removePhoto' => '1'] + $sent, [], [], InPlace::pressed(ShowProfile::DETAILS, url('/portal/profile')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/profile'));
        $removed = $this->api->callsTo('DELETE', $this->person().'/photo');
        $this->drawAfresh();
        $this->signInAsMember();
        $html = (string) $this->get('/portal/profile', InPlace::read(ShowProfile::DETAILS))->assertOk()->getContent();

        $this->assertCount(1, $removed);
        $this->assertSame(self::MEMBER_TAG, $removed[0]['headers']['If-Match'] ?? null, 'Nothing else changed, so the photo goes first, with the form\'s tag.');
        $this->assertSame([], $this->api->callsTo('PATCH', $this->person()), 'Details typed as drawn are not sent.');
        $this->assertStringContainsString('data-testid="formNoPhoto"', $this->photoGroup($html));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Your details were saved.</div>', $html);
    }

    public function test_remove_ticked_where_the_picture_is_no_photo_they_gave_saves_as_done(): void
    {
        $this->signInAsMember(['hasPhoto' => true, 'useGravatar' => true]);
        $this->api->answer('PATCH', $this->person(), 200, self::personAnswer($this->personId, ['etag' => self::SAVED_TAG, 'hasPhoto' => true]));
        $this->api->answer('DELETE', $this->person().'/photo', 404, A::refusal('notFound', 'There is no such photo.'));
        $this->api->answerFile('GET', $this->person().'/photo', self::PICTURE, 'image/png', 'photo.png');

        $sent = self::sentAsDrawn((string) $this->get('/portal/profile')->getContent(), 'profileForm');
        $this->call('PATCH', '/portal/profile', ['removePhoto' => '1'] + $sent, [], [], InPlace::pressed(ShowProfile::DETAILS, url('/portal/profile')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/profile'));
        $html = (string) $this->get('/portal/profile', InPlace::read(ShowProfile::DETAILS))->assertOk()->getContent();

        $this->assertCount(1, $this->api->callsTo('DELETE', $this->person().'/photo'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Your details were saved.</div>', $html);
        $this->assertStringNotContainsString('There is no such photo.', $html);
    }

    public function test_a_photo_refused_after_the_details_were_saved_says_so_and_draws_the_details_as_saved(): void
    {
        $this->signInAsMember();
        $sent = self::sentAsDrawn((string) $this->get('/portal/profile')->getContent(), 'profileForm');
        $this->api->answer('PATCH', $this->person(), 200, self::personAnswer($this->personId, ['etag' => self::SAVED_TAG, 'phone' => '+15555550199']));
        $this->api->answer('PUT', $this->person().'/photo', 422, A::refusal('fileRefused', 'That file is not a picture we can use.'));

        $this->call('PATCH', '/portal/profile', ['phone' => '+15555550199'] + $sent, [], ['photo' => UploadedFile::fake()->createWithContent('me.png', 'not a picture')])
            ->assertRedirect('/portal/profile');
        $this->drawAfresh();
        $this->signInAsMember(['etag' => self::SAVED_TAG, 'phone' => '+15555550199']);
        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="othersSaved">'.SeveralCallSave::OTHERS_SAVED.'</div>', $html);
        $this->assertStringContainsString('<div class="invalid-feedback" id="details-photo-error">That file is not a picture we can use.</div>', $this->photoGroup($html));
        $this->assertSame(1, substr_count($html, 'That file is not a picture we can use.'), 'The refusal is said once, beside the photo.');
        $this->assertStringContainsString('value="+15555550199"', $html, 'The details are drawn as saved.');
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::SAVED_TAG).'">', $html, 'The form carries the tag the save left.');
    }

    public function test_a_refused_change_of_the_details_sends_nothing_after_it_and_keeps_what_was_typed(): void
    {
        $this->signInAsMember();
        $this->answerFields();
        $sent = self::sentAsDrawn((string) $this->get('/portal/profile')->getContent(), 'profileForm');
        $this->api->answer('PATCH', $this->person(), 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['phone' => 'This is not a phone number.']));

        $this->call('PATCH', '/portal/profile', ['phone' => 'nine', 'values' => ['skills' => ['type' => 'text', 'value' => 'Welding']], 'removePhoto' => '1'] + $sent, [], ['photo' => UploadedFile::fake()->createWithContent('me.png', self::PICTURE)])
            ->assertRedirect('/portal/profile');

        $this->assertSame([], $this->api->callsTo('PUT', $this->person().'/profileFields'));
        $this->assertSame([], $this->api->callsTo('PUT', $this->person().'/photo'));
        $this->assertSame([], $this->api->callsTo('DELETE', $this->person().'/photo'));
        $this->get('/portal/profile')->assertSeeText('This is not a phone number.')->assertSee('value="nine"', false)->assertSee('value="Welding"', false)->assertSeeText('Choose the photo again.')->assertDontSee('data-testid="othersSaved"', false);
    }

    public function test_a_field_the_page_does_not_offer_is_not_read_and_a_forged_one_is_the_apis_to_refuse(): void
    {
        $this->signInAsMember();
        $this->answerFields();
        $sent = self::sentAsDrawn((string) $this->get('/portal/profile')->getContent(), 'profileForm');
        $this->api->answer('PUT', $this->person().'/profileFields', 200, self::personAnswer($this->personId));
        $values = $sent['values'];
        $values['skills']['value'] = 'Welding';
        $values['notes'] = ['type' => 'text', 'value' => 'Set by myself'];

        $this->api->answer('PUT', $this->person().'/profileFields', 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['values.2.fieldKey' => 'There is no such field.']));

        $this->patch('/portal/profile', ['values' => $values] + $sent)->assertRedirect('/portal/profile');
        $drawn = $sent['drawn'];
        $drawn['values']['notes'] = ['type' => 'text', 'value' => ''];
        $this->patch('/portal/profile', ['drawn' => $drawn, 'values' => $values] + $sent)->assertRedirect('/portal/profile');

        $calls = $this->api->callsTo('PUT', $this->person().'/profileFields');
        $this->assertSame(['values' => [['fieldKey' => 'skills', 'value' => 'Welding'], ['fieldKey' => 'shirt', 'value' => null]]], $calls[0]['body'], 'A field admins keep, which the page never draws, is not sent.');
        $this->assertSame(['fieldKey' => 'notes', 'value' => 'Set by myself'], $calls[1]['body']['values'][2] ?? null, 'A post that forges the field as drawn carries it on, and the API, which writes only what its caller may set, refuses it.');
    }

    public function test_the_photos_and_the_fields_own_forms_are_gone(): void
    {
        $this->signInAsMember();

        $this->get('/portal/profile/photo/edit')->assertNotFound();
        $this->get('/portal/profile/fields/edit')->assertNotFound();
        // An address no route takes answers a GET as not found, and any other method as one it does not take.
        $this->put('/portal/profile/photo', ['etag' => self::MEMBER_TAG])->assertMethodNotAllowed();
        $this->delete('/portal/profile/photo', ['etag' => self::MEMBER_TAG])->assertMethodNotAllowed();
        $this->put('/portal/profile/gravatar', ['useGravatar' => '1', 'etag' => self::MEMBER_TAG])->assertMethodNotAllowed();
        $this->put('/portal/profile/fields', ['values' => ['skills' => ['type' => 'text', 'value' => 'Welding']], 'etag' => self::MEMBER_TAG])->assertMethodNotAllowed();
        $this->assertFalse(Route::has('portal.profile.fields.edit'));
        $this->assertFalse(Route::has('portal.profile.fields.update'));
        $this->assertSame([], $this->api->callsTo('PATCH', $this->person()));
        $this->assertSame([], $this->api->callsTo('PUT', $this->person().'/profileFields'));
    }

    public function test_the_edit_form_holds_more_about_you_between_the_details_and_the_photo_without_the_admins_fields(): void
    {
        $this->signInAsMember(['profileFields' => [['fieldKey' => 'shirt', 'name' => 'Shirt size', 'type' => 'text', 'value' => 'M']]]);
        $this->answerFields();

        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();
        $group = $this->moreGroup($html);

        $this->assertStringContainsString('<h3 class="card-title" id="moreTitle">More about you</h3>', $group);
        $this->assertStringContainsString('Skills', $group);
        $this->assertMatchesRegularExpression('#<input type="text"\s+class="form-control" id="details-values-skills" name="values\[skills\]\[value\]" value=""#', $group);
        $this->assertMatchesRegularExpression('#<input type="text"\s+class="form-control" id="details-values-shirt" name="values\[shirt\]\[value\]" value="M"#', $group);
        $this->assertStringContainsString('<input type="hidden" name="values[shirt][type]" value="text"', $group);
        $this->assertStringNotContainsString('Admin notes', $html);
        $this->assertStringNotContainsString('values[notes]', $html);
        $this->assertLessThan(strpos($html, 'data-testid="moreGroup"'), strpos($html, 'name="emergencyContact[name]"'), 'It comes after the details.');
        $this->assertMatchesRegularExpression('#name="drawn\[values\]\[shirt\]\[value\]" value="M"#', $html, 'The form carries the value it was drawn with.');
    }

    public function test_where_the_organization_defines_no_field_the_edit_form_draws_no_group(): void
    {
        $this->signInAsMember();

        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="moreGroup"', $html);
        $this->assertStringNotContainsString('name="values[', $html);
    }

    public function test_one_save_sends_the_details_then_every_field_then_the_photo_each_with_the_tag_before(): void
    {
        $this->signInAsMember();
        $this->answerFields();
        $sent = self::sentAsDrawn((string) $this->get('/portal/profile')->getContent(), 'profileForm');
        $fieldsTag = '"r7c7c7c7c7c7c7c7c7c7c7c7c7c7c7c7c"';
        $this->api->answer('PATCH', $this->person(), 200, self::personAnswer($this->personId, ['etag' => self::SAVED_TAG]));
        $this->api->answer('PUT', $this->person().'/profileFields', 200, self::personAnswer($this->personId, ['etag' => $fieldsTag]));
        $this->api->answer('PUT', $this->person().'/photo', 200, self::personAnswer($this->personId, ['hasPhoto' => true]));
        $values = $sent['values'];
        $values['skills']['value'] = ' Welding ';

        $this->call('PATCH', '/portal/profile', ['phone' => '+15555550199', 'values' => $values] + $sent, [],
            ['photo' => UploadedFile::fake()->createWithContent('me.png', self::PICTURE)], InPlace::pressed(ShowProfile::DETAILS, url('/portal/profile')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/profile'));

        $written = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], array_values(array_filter($this->api->calls, static fn (array $call): bool => $call['method'] !== 'GET')));
        $this->assertSame(['PATCH '.$this->person(), 'PUT '.$this->person().'/profileFields', 'PUT '.$this->person().'/photo'], $written, 'The details, then the fields, then the photo.');
        $fields = $this->api->callsTo('PUT', $this->person().'/profileFields')[0];
        $this->assertSame(['values' => [['fieldKey' => 'skills', 'value' => 'Welding'], ['fieldKey' => 'shirt', 'value' => null]]], $fields['body'], 'Every value the form held is sent, as it always was.');
        $this->assertSame(self::SAVED_TAG, $fields['headers']['If-Match'] ?? null, 'The fields go with the tag the change answered.');
        $this->assertSame($fieldsTag, $this->api->callsTo('PUT', $this->person().'/photo')[0]['headers']['If-Match'] ?? null, 'The photo goes with the tag the fields answered.');
    }

    public function test_fields_refused_after_the_details_were_saved_say_so_send_no_photo_and_keep_what_was_typed_with_the_fresh_tag(): void
    {
        $this->signInAsMember();
        $this->answerFields();
        $sent = self::sentAsDrawn((string) $this->get('/portal/profile')->getContent(), 'profileForm');
        $this->api->answer('PATCH', $this->person(), 200, self::personAnswer($this->personId, ['etag' => self::SAVED_TAG, 'phone' => '+15555550199']));
        $this->api->answer('PUT', $this->person().'/profileFields', 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['values.1.value' => 'This is too long.']));
        $values = $sent['values'];
        $values['skills']['value'] = 'Typed here';
        $values['shirt']['value'] = 'Far too long';

        $this->call('PATCH', '/portal/profile', ['phone' => '+15555550199', 'values' => $values] + $sent, [],
            ['photo' => UploadedFile::fake()->createWithContent('me.png', self::PICTURE)])
            ->assertRedirect('/portal/profile');
        $this->drawAfresh();
        $this->signInAsMember(['etag' => self::SAVED_TAG, 'phone' => '+15555550199']);
        $this->answerFields();
        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();
        $group = $this->moreGroup($html);

        $this->assertSame([], $this->api->callsTo('PUT', $this->person().'/photo'), 'Nothing after the refusal is sent.');
        $this->assertStringContainsString('data-testid="othersSaved">'.SeveralCallSave::SOME_SAVED.'</div>', $html);
        $this->assertStringContainsString('data-testid="moreNotSaved">Some of what was entered needs another look.</div>', $group);
        $this->assertSame(1, substr_count($html, 'Some of what was entered needs another look.'), 'The refusal is said once, above the fields.');
        $this->assertStringContainsString('<div class="invalid-feedback" id="details-values-shirt-error">This is too long.</div>', $group);
        $this->assertStringContainsString('value="Typed here"', $group);
        $this->assertStringContainsString('value="Far too long"', $group);
        $this->assertStringContainsString('Choose the photo again.', $this->photoGroup($html));
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::SAVED_TAG).'">', $html, 'The form carries the tag the saved details left.');
    }

    public function test_the_form_draws_each_type_and_its_save_sends_every_value_in_its_types_form(): void
    {
        $this->signInAsMember(['profileFields' => [['fieldKey' => 'size', 'name' => 'Size', 'type' => 'choice', 'value' => 'XL'], ['fieldKey' => 'hasCar', 'name' => 'Has a car', 'type' => 'boolean', 'value' => false]]]);
        $field = static fn (string $key, string $name, string $type, ?array $choices = null): array => ['key' => $key, 'etag' => '"r4d7533d3649fbad0b8bd13d119433cab"', 'name' => $name, 'type' => $type, 'choices' => $choices, 'visibility' => 'profile', 'inWebsiteDirectory' => false, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
        $this->api->answer('GET', '/api/v1/profileFields', 200, A::list([$field('size', 'Size', 'choice', ['S', 'M']), $field('hasCar', 'Has a car', 'boolean'), $field('skills', 'Skills', 'multipleChoice', ['Welding', 'Wood']), $field('height', 'Height', 'number')]));

        $group = (string) $this->get('/portal/profile')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<option value="XL"\s*selected>XL \(no longer offered\)</option>#', $group);
        $this->assertMatchesRegularExpression('#<option value="false"\s*selected>No</option>#', $group);
        $this->assertMatchesRegularExpression('#type="checkbox" name="values\[skills\]\[value\]\[\]" value="Welding"#', $group);
        $this->assertMatchesRegularExpression('#<input type="number"\s+class="form-control" id="details-values-height" name="values\[height\]\[value\]" value=""#', $group);

        $drawn = self::sentAsDrawn($group, 'profileForm')['drawn'];
        $drawn['values'] += ['note' => ['type' => 'text', 'value' => ''], 'joined' => ['type' => 'date', 'value' => '']];
        $this->drawAfresh();
        $this->signInAsMember();
        $this->api->answer('PATCH', $this->person(), 200, self::personAnswer($this->personId, ['etag' => self::SAVED_TAG]));
        $this->api->answer('PUT', $this->person().'/profileFields', 200, self::personAnswer($this->personId));
        $this->call('PATCH', '/portal/profile', ['phone' => '+15555550199', 'etag' => self::MEMBER_TAG, 'drawn' => $drawn, 'values' => [
            'size' => ['type' => 'choice', 'value' => 'XL'],
            'hasCar' => ['type' => 'boolean', 'value' => 'true'],
            'skills' => ['type' => 'multipleChoice', 'value' => ['Welding', 'Wood']],
            'height' => ['type' => 'number', 'value' => ' 3.5 '],
            'note' => ['type' => 'text', 'value' => ' Hi '],
            'joined' => ['type' => 'date', 'value' => ''],
        ]])->assertRedirect('/portal/profile');

        $this->assertSame(['values' => [
            ['fieldKey' => 'size', 'value' => 'XL'],
            ['fieldKey' => 'hasCar', 'value' => true],
            ['fieldKey' => 'skills', 'value' => ['Welding', 'Wood']],
            ['fieldKey' => 'height', 'value' => 3.5],
            ['fieldKey' => 'note', 'value' => 'Hi'],
            ['fieldKey' => 'joined', 'value' => null],
        ]], $this->api->callsTo('PUT', $this->person().'/profileFields')[0]['body'], 'A choice no longer offered is sent back unchanged.');
    }

    /**
     * Answer the list of the organization's fields: one seen wherever the name is, one seen as the contact
     * details are, and one admins keep.
     */
    private function answerFields(): void
    {
        $field = static fn (string $key, string $name, string $visibility): array => ['key' => $key, 'etag' => '"r4d7533d3649fbad0b8bd13d119433cab"', 'name' => $name, 'type' => 'text', 'choices' => null, 'visibility' => $visibility, 'inWebsiteDirectory' => false, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
        $this->api->answer('GET', '/api/v1/profileFields', 200, A::list([$field('skills', 'Skills', 'profile'), $field('shirt', 'Shirt size', 'profile'), $field('notes', 'Admin notes', 'admin')]));
    }

    /**
     * The card More about you of the profile's form.
     *
     * @param  string  $html  The form's page.
     */
    private function moreGroup(string $html): string
    {
        $this->assertSame(1, preg_match('#<section class="card mh-card" aria-labelledby="moreTitle"\s*data-testid="moreGroup"\s*>.*?</section>#s', $html, $group));

        return $group[0] ?? '';
    }

    /**
     * The card of the photo of the profile's form.
     *
     * @param  string  $html  The form's page.
     */
    private function photoGroup(string $html): string
    {
        $this->assertSame(1, preg_match('#<section class="card mh-card" aria-labelledby="photoTitle"\s*data-testid="photoGroup"\s*>.*?</section>#s', $html, $group));

        return $group[0] ?? '';
    }

    /**
     * The form of the page, from its opening tag to its closing one.
     *
     * @param  string  $html  The page.
     */
    private function part(string $html): string
    {
        $this->assertSame(1, preg_match('#<form id="profileForm".*?</form>#s', $html, $form));

        return $form[0] ?? '';
    }
}
