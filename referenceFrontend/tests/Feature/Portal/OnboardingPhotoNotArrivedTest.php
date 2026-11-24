<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Support\Kit\FileUploads;
use Illuminate\Http\UploadedFile;

/**
 * A photo chosen at onboarding that did not arrive whole (docs/design.md MEM-22, MEM-13): the form says
 * so beside the field, with what the person can do and the largest file the frontend reads, and never
 * that nothing was chosen; nothing is sent to the API. The form carries the same sentence for the
 * in-place script, which draws it where the web server refused the whole request (public/assets/parts.js).
 */
final class OnboardingPhotoNotArrivedTest extends PortalTestCase
{
    /** The person onboarded. */
    private const string NEW_MEMBER = 'newMemberxxxxxxxxxxxxx';

    /** Their page. */
    private const string PAGE = '/portal/onboarding/'.self::NEW_MEMBER;

    public function test_a_photo_too_large_for_php_is_said_not_to_have_arrived_beside_the_field_and_is_not_sent(): void
    {
        $this->signInAsMember(permissions: ['members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.privatePhoto.edit']);
        $chosen = UploadedFile::fake()->createWithContent('photo.jpg', 'partial');
        $tooLarge = new UploadedFile($chosen->getPathname(), 'photo.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true);
        $words = $this->app->make(FileUploads::class)->notArrived();

        $this->call('POST', self::PAGE.'/privatePhoto', ['_method' => 'PUT'], [], ['photo' => $tooLarge])
            ->assertRedirect(self::PAGE.'/privatePhoto/edit');

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/people/'.self::NEW_MEMBER.'/privatePhoto'));
        $this->api->answer('GET', '/api/v1/people/'.self::NEW_MEMBER, 200, self::personAnswer(self::NEW_MEMBER));
        $html = (string) $this->get(self::PAGE.'/privatePhoto/edit')->assertOk()->getContent();
        $this->assertStringContainsString('<div class="invalid-feedback" id="privatePhoto-file-error">'.e($words).'</div>', $html);
        $this->assertStringNotContainsString('Take a photo, or choose one.', $html);
        $this->assertStringContainsString('enctype="multipart/form-data" data-mh-file-not-arrived="'.e($words).'"', $html);
    }
}
