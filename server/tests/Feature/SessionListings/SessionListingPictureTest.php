<?php

declare(strict_types=1);

namespace Tests\Feature\SessionListings;

use App\Contracts\Capabilities\SessionListingRequest;
use App\Enums\Catalogue\HookName;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramPicture;
use App\Models\Sessions\Session;
use App\Services\Programs\ProgramPictures;
use App\Services\Programs\ProgramSessionChanges;
use App\Support\Files\PictureUrls;
use App\Support\Integrations\InstalledPlugin;
use Tests\ApiTestCase;
use Tests\Support\Files\LocalStorageInTest;

/**
 * A listing carries its session's picture, its program's (docs/design.md EVT-38, EVT-13, EVT-2, EVT-1): a
 * publisher is handed it by the frontend's URL of it, at the program's address, with its media type, width and
 * height, and a new picture is a change it is posted again; a transport, whose post shows no picture, posts
 * nothing for it; a session for members is listed with its picture as any; a session of a class and of an
 * event alike is listed with its program's; and a listing that waits to be posted by hand gives the picture
 * beside its words. On a local disk store of files in the test's own plugin folders.
 */
final class SessionListingPictureTest extends SessionListingsTestCase
{
    use LocalStorageInTest;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The store of files is placed in the folders this part's tests read, beside the places.
        $this->localStorageRoot = $this->folders->root;
        $this->placeLocalStorage();
    }

    public function test_a_new_picture_is_posted_again_to_a_publisher_by_its_url_and_to_a_transport_nothing(): void
    {
        $publisher = $this->publisher();
        [, $place] = $this->transport();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);
        $this->assertNull($this->lastListing($publisher)->picture, 'An event with no picture is posted with none.');

        $picture = $this->picture($session, 40, 30);
        $this->announce(HookName::SessionChanged, $session, [ProgramSessionChanges::PICTURE]);
        $this->work([$session]);

        $this->assertSame(1, $this->callsOf($publisher, 'change'), 'A new picture is a change of the listing.');
        $handed = $this->lastListing($publisher)->picture;
        $this->assertNotNull($handed);
        $this->assertSame([self::FRONTEND.PictureUrls::programPicturePath($this->programOf($session)->public_id, $picture->publicId()), 'image/png', 40, 30], [$handed->url, $handed->mediaType, $handed->width, $handed->height]);
        $this->assertCount(1, $this->outbox->to($place), 'A transport\'s post shows no picture, so it posts nothing for one.');
    }

    public function test_a_class_is_listed_with_its_programs_picture_at_the_programs_address(): void
    {
        $publisher = $this->publisher();
        $details = $this->ground->membersProgram($this->money(0), 10);
        $session = $this->event('Sewing class', ['programId' => $details->id, 'audience' => ProgramAudience::Everyone, 'registration' => SessionRegistration::None, 'prices.member' => null, 'prices.nonmember' => null, 'description' => null]);
        $picture = $this->picture($session, 24, 12);

        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);

        $handed = $this->lastListing($publisher)->picture;
        $this->assertNotNull($handed);
        $this->assertSame([self::FRONTEND.PictureUrls::programPicturePath($details->id, $picture->publicId()), 24, 12], [$handed->url, $handed->width, $handed->height]);
    }

    public function test_an_event_for_members_is_listed_with_its_picture_as_any_event(): void
    {
        $publisher = $this->publisher();
        $members = $this->event('Members social', ['audience' => ProgramAudience::Members, 'registration' => SessionRegistration::None, 'prices.nonmember' => null]);
        $this->picture($members, 8, 8);

        $this->announce(HookName::SessionPublished, $members);
        $this->work([$members]);

        $this->assertSame('Members social', $this->lastListing($publisher)->title);
        $this->assertNotNull($this->lastListing($publisher)->picture);
    }

    public function test_a_listing_that_waits_to_be_posted_by_hand_gives_the_picture_beside_its_words(): void
    {
        $publisher = $this->publisher();
        $this->script->misbehave($publisher->name(), 'post', 'refuse');
        $session = $this->event();
        $bare = $this->event('Bare night');
        $picture = $this->picture($session, 16, 9);
        foreach ([$session, $bare] as $each) {
            $this->announce(HookName::SessionPublished, $each);
        }
        $this->work([$session, $bare]);
        [, $admin] = $this->admin();

        $read = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $admin)->assertStatus(200);
        $this->assertSame(['url' => self::FRONTEND.PictureUrls::programPicturePath($this->programOf($session)->public_id, $picture->publicId()), 'mediaType' => 'image/png', 'width' => 16, 'height' => 9], ApiTestCase::withoutTags($read->json('listings.0.prepared.picture')));
        $this->callOperation('GET', '/api/v1/sessions/'.$bare->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('listings.0.prepared.title', 'Bare night')->assertJsonMissingPath('listings.0.prepared.picture');
    }

    /**
     * Give a session's program a picture, as the programs part sets it.
     *
     * @param  Session  $session  The session.
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    private function picture(Session $session, int $width, int $height): ProgramPicture
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $file = new \SplTempFileObject;
        $file->fwrite("\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", $width), $height))).$chunk('IEND', ''));
        $file->rewind();
        $set = $this->app->make(ProgramPictures::class)->set($this->programOf($session), $file);
        $this->assertIsArray($set);

        return $set[0];
    }

    /**
     * The program a session is of.
     *
     * @param  Session  $session  The session.
     */
    private function programOf(Session $session): Program
    {
        return $this->stored(Program::class)->whereKey($session->program_id)->sole();
    }

    /**
     * The last listing a publisher was handed.
     *
     * @param  InstalledPlugin  $publisher  The publisher.
     */
    private function lastListing(InstalledPlugin $publisher): SessionListingRequest
    {
        $handed = $this->script->listings[$publisher->name()] ?? [];
        $last = end($handed);
        $this->assertInstanceOf(SessionListingRequest::class, $last);

        return $last;
    }
}
