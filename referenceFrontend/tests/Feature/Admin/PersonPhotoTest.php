<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\RemovePersonPhoto;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Middleware\AnswerModal;
use Illuminate\Http\UploadedFile;
use Tests\Support\InPlace;

/**
 * A person's photo, first in the Details card of their page (docs/design.md MEM-13): drawn into the page
 * with Change the photo and Remove the photo wherever they have a picture, or "No photo." with Add a photo,
 * each disabled for an admin who may not change the person's details; a refused read drawn in the card; the
 * form, the kit's photo field, sends the bytes and its save and a removal redraw the card in place; a removal
 * the server answers not found, their picture being their Gravatar, says there is no uploaded photo to remove.
 */
final class PersonPhotoTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string FORM = self::PAGE.'/photo';

    /** A picture's bytes, as the server would answer them. */
    private const string PICTURE = "\x89PNG\r\n\x1a\nportrait";

    public function test_the_card_draws_the_photo_into_the_page_with_change_and_remove(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['hasPhoto' => true]));
        $this->api->answerFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');

        $card = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->assertStringContainsString('src="data:image/png;base64,'.base64_encode(self::PICTURE).'" alt="Sample Person\'s photo"', $card);
        $this->assertStringContainsString('href="http://localhost'.self::FORM.'/edit" data-mh-modal data-mh-target="'.ShowPerson::DETAILS.'" data-testid="changePersonPhoto">Change the photo</a>', $card);
        $this->assertStringContainsString('Remove Sample Person&#039;s photo?', $card);
        $this->assertStringContainsString('It is no longer kept, and no longer shows in the directory or on the page of a class they teach.', $card);
        $this->assertStringContainsString('action="http://localhost'.self::FORM.'" data-mh-target="'.ShowPerson::DETAILS.'"', $card);
        $this->assertStringNotContainsString('Add a photo', $card);
        $this->assertLessThan(strpos($card, '<dt>Email</dt>'), strpos($card, 'data-testid="personPhoto"'), 'The photo comes first in the card.');
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/photo'), 'The photo is read once, by the page.');
    }

    public function test_with_none_the_card_says_so_and_offers_to_add_one(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $card = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->assertStringContainsString('No photo.', $card);
        $this->assertStringContainsString('href="http://localhost'.self::FORM.'/edit" data-mh-modal data-mh-target="'.ShowPerson::DETAILS.'" data-testid="addPersonPhoto">Add a photo</a>', $card);
        $this->assertStringNotContainsString('Remove the photo', $card);
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/photo'), 'The record says there is none, so none is asked for.');
    }

    public function test_a_photo_the_record_says_is_there_and_is_not_found_is_drawn_as_a_refusal_once(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['hasPhoto' => true]));
        $this->api->answer('GET', self::PERSON.'/photo', 404, self::refusal('notFound', 'There is no such photo.'));

        $card = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->assertSame(1, substr_count($card, 'There is no such photo.'));
        $this->assertStringNotContainsString('No photo.', $card);
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/photo'));
    }

    public function test_a_refused_read_is_drawn_in_the_card_and_a_person_whose_contact_details_are_not_given_reads_none(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['hasPhoto' => true]));
        $this->api->answer('GET', self::PERSON.'/photo', 503, self::refusal('unavailable', 'Photos cannot be read just now.'));
        $notShown = self::person(self::OTHER);
        unset($notShown['contactPoints'], $notShown['hasPhoto']);
        $this->api->answer('GET', self::PERSON, 200, $notShown);

        $refused = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());
        $notGiven = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->assertStringContainsString('Photos cannot be read just now.', $refused);
        $this->assertStringNotContainsString('Add a photo', $refused);
        $this->assertStringNotContainsString('data-testid="personPhoto"', $notGiven);
        $this->assertStringNotContainsString('No photo.', $notGiven);
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/photo'), 'The photo is not read where the read did not give the contact details.');
    }

    public function test_an_admin_who_may_not_change_the_person_finds_the_three_controls_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['hasPhoto' => true]));
        $this->api->answerFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $with = $this->get(self::PAGE)->assertOk();
        $none = $this->get(self::PAGE)->assertOk();

        self::assertControlDisabled($with, 'changePersonPhoto');
        self::assertControlDisabled($with, 'removePersonPhoto');
        self::assertControlDisabled($none, 'addPersonPhoto');
        $this->assertStringNotContainsString('/photo/edit', (string) $with->getContent().$none->getContent(), 'Neither leads to the form.');
    }

    public function test_the_form_sends_the_bytes_and_its_save_redraws_the_card_from_the_modal_and_as_a_page(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate);
        $kept = self::person(self::OTHER, ['hasPhoto' => true]);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('PUT', self::PERSON.'/photo', 200, $kept);
        $this->api->answer('PUT', self::PERSON.'/photo', 200, $kept);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['hasPhoto' => true]));
        $this->api->answerFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');

        $form = $this->get(self::FORM.'/edit')->assertOk();
        $form->assertSee('data-mh-modal-body', false)->assertSee('<h1 class="mh-modal__title" id="personPhotoTitle">Photo</h1>', false)
            ->assertSee('enctype="multipart/form-data"', false)->assertSee('name="_method" value="PUT"', false)
            ->assertSee('id="personPhoto-file" name="photo"', false)->assertSee('data-mh-camera="personPhoto-file"', false)
            ->assertSee('>Save the photo</button>', false)->assertSee('<input type="hidden" name="etag" value="'.e(self::PERSON_TAG).'">', false);
        $this->call('PUT', self::FORM, ['etag' => self::PERSON_TAG], [], ['photo' => UploadedFile::fake()->createWithContent('photo.png', self::PICTURE)], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::DETAILS))->assertOk()->getContent();
        $this->put(self::FORM, ['photo' => UploadedFile::fake()->createWithContent('again.png', self::PICTURE.'2'), 'etag' => self::PERSON_TAG])
            ->assertRedirect('http://localhost'.self::PAGE)->assertSessionHas('admin.done', 'The photo was saved.');

        $this->assertStringContainsString('data-testid="personPicture"', InPlace::part($html, 'personDetails'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The photo was saved.</div>', $html);
        $this->assertSame([self::PICTURE, self::PICTURE.'2'], array_column($this->api->callsTo('PUT', self::PERSON.'/photo'), 'body'));
        $this->assertSame([self::PERSON_TAG, self::PERSON_TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('PUT', self::PERSON.'/photo')), 'The photo goes with the tag of the person the form was drawn from.');
    }

    public function test_a_file_the_api_refuses_is_said_beside_the_field(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate);
        $this->api->answer('PUT', self::PERSON.'/photo', 422, self::refusal('fileRefused', 'That file is not a picture we can use.'));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->put(self::FORM, ['photo' => UploadedFile::fake()->createWithContent('photo.png', 'not a picture'), 'etag' => self::PERSON_TAG])->assertRedirect('http://localhost'.self::FORM.'/edit');

        $this->get(self::FORM.'/edit')->assertOk()->assertSee('<div class="invalid-feedback" id="personPhoto-file-error">That file is not a picture we can use.</div>', false);
    }

    public function test_remove_confirms_and_redraws_the_card_in_place(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate);
        $this->api->answer('DELETE', self::PERSON.'/photo', 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->call('DELETE', self::FORM, ['etag' => self::PERSON_TAG], [], [], InPlace::pressed(ShowPerson::DETAILS, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::DETAILS))->assertOk()->getContent();

        $this->assertStringContainsString('No photo.', InPlace::part($html, 'personDetails'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The photo was removed.</div>', $html);
        $this->assertCount(1, $this->api->callsTo('DELETE', self::PERSON.'/photo'));
    }

    public function test_remove_where_the_picture_is_no_uploaded_photo_says_so_in_the_card(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate);
        $this->api->answer('DELETE', self::PERSON.'/photo', 404, self::refusal('notFound', 'There is no such photo.'));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['hasPhoto' => true]));
        $this->api->answerFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');

        $this->call('DELETE', self::FORM, ['etag' => self::PERSON_TAG], [], [], InPlace::pressed(ShowPerson::DETAILS, 'http://localhost'.self::PAGE))
            ->assertRedirect('http://localhost'.self::PAGE);
        $card = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowPerson::DETAILS))->assertOk()->getContent(), 'personDetails');

        $this->assertSame(1, substr_count($card, RemovePersonPhoto::NO_UPLOAD));
        $this->assertStringNotContainsString('There is no such photo.', $card);
        $this->assertStringContainsString('data-testid="personPicture"', $card);
    }

    /**
     * The Details card, as the page draws it.
     *
     * @param  string  $html  The page.
     */
    private static function card(string $html): string
    {
        self::assertSame(1, preg_match('#<section id="personDetails" data-mh-part class="card" aria-labelledby="detailsTitle" data-testid="details">.*?</section>#s', $html, $found), 'The page draws the card.');

        return $found[0] ?? '';
    }
}
