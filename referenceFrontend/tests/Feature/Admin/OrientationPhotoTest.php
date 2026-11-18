<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use Illuminate\Http\UploadedFile;

/**
 * A person's orientation photo on their page (docs/design.md MEM-13, MEM-18): the card draws the photo
 * into the page with Replace, or says there is none with Add a photo, each offered only to an admin who
 * may set it, and nothing removes it; the one form sends the bytes chosen or taken, and a refusal is shown
 * on it in the API's words.
 */
final class OrientationPhotoTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string FORM = self::PAGE.'/orientationPhoto';

    /** A picture's bytes, as the server would answer them. */
    private const string PICTURE = "\x89PNG\r\n\x1a\nsample";

    public function test_the_card_draws_the_photo_into_the_page_with_replace_and_no_remove(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersOrientationPhotoSet);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answerFile('GET', self::PERSON.'/orientationPhoto', self::PICTURE, 'image/png', 'orientationPhoto.png');

        $page = $this->get(self::PAGE)->assertOk();

        $card = self::card((string) $page->getContent());
        $this->assertStringContainsString('<h2 class="card-title" id="orientationPhotoTitle">Orientation photo</h2>', $card);
        $this->assertStringContainsString('class="mh-orientation-photo" src="data:image/png;base64,'.base64_encode(self::PICTURE).'"', $card);
        $this->assertStringContainsString('href="http://localhost'.self::FORM.'/edit" data-mh-modal data-testid="replaceOrientationPhoto">Replace</a>', $card);
        $this->assertStringNotContainsString('Remove', $card);
        $this->assertStringNotContainsString('Add a photo', $card);
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/orientationPhoto'), 'The photo is read once, by the page.');
    }

    public function test_with_none_the_card_says_so_and_offers_to_add_one(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersOrientationPhotoSet);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $card = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->assertStringContainsString('No orientation photo', $card);
        $this->assertStringContainsString('href="http://localhost'.self::FORM.'/edit" data-mh-modal data-testid="addOrientationPhoto">Add a photo</a>', $card);
        $this->assertStringNotContainsString('<img', $card);
    }

    public function test_an_admin_who_may_see_the_photo_and_not_set_it_is_offered_neither_replace_nor_add(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answerFile('GET', self::PERSON.'/orientationPhoto', self::PICTURE, 'image/png', 'orientationPhoto.png');
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $with = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());
        $none = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->assertStringContainsString('data-testid="orientationPicture"', $with);
        $this->assertStringNotContainsString('Replace', $with);
        $this->assertStringContainsString('No orientation photo', $none);
        $this->assertStringNotContainsString('Add a photo', $none);
    }

    public function test_the_form_offers_the_camera_and_adding_then_replacing_sends_the_bytes_and_goes_to_the_person(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersOrientationPhotoSet);
        $kept = ['personId' => self::OTHER, 'type' => 'png', 'sizeBytes' => strlen(self::PICTURE), 'keptAt' => self::at('-1 minute')];
        $this->api->answer('PUT', self::PERSON.'/orientationPhoto', 200, $kept);
        $this->api->answer('PUT', self::PERSON.'/orientationPhoto', 200, $kept);

        $form = $this->get(self::FORM.'/edit')->assertOk();
        $form->assertSee('data-mh-modal-body', false)->assertSee('<h1 class="mh-modal__title" id="orientationPhotoTitle">Orientation photo</h1>', false)
            ->assertSee('enctype="multipart/form-data"', false)->assertSee('name="_method" value="PUT"', false)
            ->assertSee('accept="image/*" capture="environment"', false)->assertSee('A PNG, JPEG, GIF or WebP picture.')->assertSee('>Save</button>', false);
        $this->put(self::FORM, ['photo' => UploadedFile::fake()->createWithContent('photo.png', self::PICTURE)])
            ->assertRedirect('http://localhost'.self::PAGE)->assertSessionHas('admin.done', 'The orientation photo was saved.');
        $this->put(self::FORM, ['photo' => UploadedFile::fake()->createWithContent('again.png', self::PICTURE.'2')])
            ->assertRedirect('http://localhost'.self::PAGE);

        $sent = $this->api->callsTo('PUT', self::PERSON.'/orientationPhoto');
        $this->assertSame([self::PICTURE, self::PICTURE.'2'], array_column($sent, 'body'));
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON), 'The form reads nothing.');
    }

    public function test_a_file_the_api_refuses_is_shown_on_the_form_in_its_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersOrientationPhotoSet);
        $this->api->answer('PUT', self::PERSON.'/orientationPhoto', 422, self::refusal('fileRefused', 'That file is not a picture we can use.'));

        $this->put(self::FORM, ['photo' => UploadedFile::fake()->createWithContent('photo.png', 'not a picture')])->assertRedirect('http://localhost'.self::FORM.'/edit');
        $this->get(self::FORM.'/edit')->assertOk()->assertSeeText('That file is not a picture we can use.');
        $this->put(self::FORM, [])->assertRedirect('http://localhost'.self::FORM.'/edit')->assertSessionHas('admin.refusal.fields.photo', 'Choose a photo, or take one.');

        $this->assertCount(1, $this->api->callsTo('PUT', self::PERSON.'/orientationPhoto'), 'A form with no file reaches no address.');
    }

    /**
     * The Orientation photo card, as the page draws it.
     *
     * @param  string  $html  The page.
     */
    private static function card(string $html): string
    {
        self::assertSame(1, preg_match('#<section class="card" aria-labelledby="orientationPhotoTitle" data-testid="orientationPhoto">.*?</section>#s', $html, $found), 'The page draws the card.');

        return $found[0] ?? '';
    }
}
