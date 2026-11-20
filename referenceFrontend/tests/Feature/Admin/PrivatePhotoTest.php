<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Middleware\AnswerModal;
use Illuminate\Http\UploadedFile;
use Tests\Support\InPlace;

/**
 * A person's private photo on their page (docs/design.md MEM-13, MEM-18): the card draws the photo
 * into the page with Replace, or says there is none with Add a photo, each drawn disabled for an admin who
 * may not set it, and nothing removes it; the one form, the kit's photo field, sends the bytes chosen or
 * taken, and a refusal is shown on it in the API's words.
 */
final class PrivatePhotoTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string FORM = self::PAGE.'/privatePhoto';

    /** A picture's bytes, as the server would answer them. */
    private const string PICTURE = "\x89PNG\r\n\x1a\nsample";

    /** When the private photo was taken, as the person's record says. */
    private const array TAKEN = ['takenAt' => '2030-01-15T09:30:00Z', 'takenBy' => null];

    public function test_the_card_draws_the_photo_into_the_page_with_replace_and_no_remove_and_the_page_loads_the_camera(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPrivatePhotoSet);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['privatePhoto' => self::TAKEN]));
        $this->api->answerFile('GET', self::PERSON.'/privatePhoto', self::PICTURE, 'image/png', 'privatePhoto.png');

        $page = $this->get(self::PAGE)->assertOk();

        $card = self::card((string) $page->getContent());
        $this->assertStringContainsString('<h2 class="card-title" id="privatePhotoTitle">Private photo</h2>', $card);
        $this->assertStringContainsString('class="mh-private-photo" src="data:image/png;base64,'.base64_encode(self::PICTURE).'"', $card);
        $this->assertStringContainsString('href="http://localhost'.self::FORM.'/edit" data-mh-modal data-mh-target="'.ShowPerson::PHOTO.'" data-testid="replacePrivatePhoto">Replace</a>', $card);
        $this->assertStringNotContainsString('Remove', $card);
        $this->assertStringNotContainsString('Add a photo', $card);
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/privatePhoto'), 'The photo is read once, by the page.');
        $this->assertMatchesRegularExpression('#<script src="/assets/camera\.js\?v=\d+" defer></script>#', (string) $page->getContent(), 'The form opens in a modal over the page, which takes the picture.');
    }

    public function test_with_none_the_card_says_so_and_offers_to_add_one(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPrivatePhotoSet);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $card = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->assertStringContainsString('No private photo', $card);
        $this->assertStringContainsString('href="http://localhost'.self::FORM.'/edit" data-mh-modal data-mh-target="'.ShowPerson::PHOTO.'" data-testid="addPrivatePhoto">Add a photo</a>', $card);
        $this->assertStringNotContainsString('<img', $card);
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/privatePhoto'), 'The record says there is none, so none is asked for.');
    }

    public function test_an_admin_who_may_see_the_photo_and_not_set_it_finds_replace_and_add_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['privatePhoto' => self::TAKEN]));
        $this->api->answerFile('GET', self::PERSON.'/privatePhoto', self::PICTURE, 'image/png', 'privatePhoto.png');
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $with = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());
        $none = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->assertStringContainsString('data-testid="orientationPicture"', $with);
        $this->assertStringContainsString('<button type="button" class="btn btn-outline-secondary btn-sm" disabled title="You do not have permission for this." data-testid="replacePrivatePhoto">Replace<span class="visually-hidden">, You do not have permission for this.</span></button>', $with);
        $this->assertStringContainsString('No private photo', $none);
        $this->assertStringContainsString('<button type="button" class="btn btn-outline-secondary btn-sm" disabled title="You do not have permission for this." data-testid="addPrivatePhoto">Add a photo<span class="visually-hidden">, You do not have permission for this.</span></button>', $none);
        $this->assertStringNotContainsString('privatePhoto/edit', $with.$none, 'Neither leads to the form.');
    }

    public function test_the_form_offers_the_camera_and_adding_then_replacing_sends_the_bytes_and_goes_to_the_person(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPrivatePhotoSet);
        $kept = self::person(self::OTHER, ['privatePhoto' => self::TAKEN]);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('PUT', self::PERSON.'/privatePhoto', 200, $kept);
        $this->api->answer('PUT', self::PERSON.'/privatePhoto', 200, $kept);

        $form = $this->get(self::FORM.'/edit')->assertOk();
        $form->assertSee('data-mh-modal-body', false)->assertSee('<h1 class="mh-modal__title" id="privatePhotoTitle">Private photo</h1>', false)
            ->assertSee('enctype="multipart/form-data"', false)->assertSee('name="_method" value="PUT"', false)
            ->assertSee('<label class="form-label required" for="privatePhoto-file">Private photo</label>', false)
            ->assertSee('id="privatePhoto-file" name="photo"', false)->assertSee('A PNG, JPEG, GIF or WebP picture.')
            ->assertSee('<div class="mt-3" data-mh-camera="privatePhoto-file" data-testid="privatePhotoCamera" hidden>', false)
            ->assertSee('accept="image/*" capture="environment"', false)
            ->assertSeeInOrder(['>Take a picture</button>', '>Capture</button>', '>Retake</button>', '>Save</button>'], false)->assertDontSee('Remove');
        $form->assertSee('<input type="hidden" name="etag" value="'.e(self::PERSON_TAG).'">', false);
        $this->assertMatchesRegularExpression('#<script src="/assets/camera\.js\?v=\d+" defer></script>#', (string) $form->getContent());
        $this->put(self::FORM, ['photo' => UploadedFile::fake()->createWithContent('photo.png', self::PICTURE), 'etag' => self::PERSON_TAG])
            ->assertRedirect('http://localhost'.self::PAGE)->assertSessionHas('admin.done', 'The private photo was saved.');
        $this->put(self::FORM, ['photo' => UploadedFile::fake()->createWithContent('again.png', self::PICTURE.'2'), 'etag' => self::PERSON_TAG])
            ->assertRedirect('http://localhost'.self::PAGE);

        $sent = $this->api->callsTo('PUT', self::PERSON.'/privatePhoto');
        $this->assertSame([self::PICTURE, self::PICTURE.'2'], array_column($sent, 'body'));
        $this->assertSame([self::PERSON_TAG, self::PERSON_TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $sent), 'The photo goes with the tag of the person the form was drawn from.');
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON), 'The form reads the person once, for their tag.');
    }

    public function test_a_file_the_api_refuses_is_shown_on_the_form_in_its_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPrivatePhotoSet);
        $this->api->answer('PUT', self::PERSON.'/privatePhoto', 422, self::refusal('fileRefused', 'That file is not a picture we can use.'));
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->put(self::FORM, ['photo' => UploadedFile::fake()->createWithContent('photo.png', 'not a picture'), 'etag' => self::PERSON_TAG])->assertRedirect('http://localhost'.self::FORM.'/edit');
        $this->get(self::FORM.'/edit')->assertOk()->assertSeeText('That file is not a picture we can use.');
        $this->put(self::FORM, [])->assertRedirect('http://localhost'.self::FORM.'/edit')->assertSessionHas('admin.refusal.fields.photo', 'Choose a photo, or take one.');
        $this->get(self::FORM.'/edit')->assertOk()->assertSee('<div class="invalid-feedback" id="privatePhoto-file-error">Choose a photo, or take one.</div>', false)
            ->assertSee('data-mh-camera="privatePhoto-file"', false);

        $this->assertCount(1, $this->api->callsTo('PUT', self::PERSON.'/privatePhoto'), 'A form with no file reaches no address.');
    }

    public function test_a_photo_saved_from_the_modal_redraws_its_card_in_place(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPrivatePhotoSet);
        $this->api->answer('PUT', self::PERSON.'/privatePhoto', 200, self::person(self::OTHER, ['privatePhoto' => self::TAKEN]));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['privatePhoto' => self::TAKEN]));
        $this->api->answerFile('GET', self::PERSON.'/privatePhoto', self::PICTURE, 'image/png', 'privatePhoto.png');

        $this->call('PUT', self::FORM, ['etag' => self::PERSON_TAG], [], ['photo' => UploadedFile::fake()->createWithContent('photo.png', self::PICTURE)], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::PHOTO))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="orientationPicture"', InPlace::part($html, 'personPrivatePhoto'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The private photo was saved.</div>', $html);
    }

    /**
     * The Private photo card, as the page draws it.
     *
     * @param  string  $html  The page.
     */
    private static function card(string $html): string
    {
        self::assertSame(1, preg_match('#<section id="personPrivatePhoto" data-mh-part class="card" aria-labelledby="privatePhotoTitle" data-testid="privatePhoto">.*?</section>#s', $html, $found), 'The page draws the card.');

        return $found[0] ?? '';
    }
}
