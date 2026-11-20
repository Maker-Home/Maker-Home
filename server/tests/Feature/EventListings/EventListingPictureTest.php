<?php

declare(strict_types=1);

namespace Tests\Feature\EventListings;

use App\Contracts\Capabilities\EventListingRequest;
use App\Enums\Catalogue\HookName;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Models\Courses\Course;
use App\Models\Courses\CoursePicture;
use App\Models\Events\Event;
use App\Models\Events\EventPicture;
use App\Services\Courses\CoursePictures;
use App\Services\Events\EventPictures;
use App\Support\Integrations\InstalledPlugin;
use Tests\ApiTestCase;
use Tests\Support\Files\LocalStorageInTest;

/**
 * A listing carries its event's picture (docs/design.md EVT-38, EVT-13, EVT-2): a publisher is handed it by
 * the frontend's address of it, with its media type, width and height, and a new picture is a change it is
 * posted again; a transport, whose post shows no picture, posts nothing for it; an event for members is
 * listed in the short form, with none; a class is listed with its course's picture, at the class's own
 * address; and a listing that waits to be posted by hand gives the picture beside its words. On a local disk store of files in the test's own plugin folders.
 */
final class EventListingPictureTest extends EventListingsTestCase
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

    public function test_a_new_picture_is_posted_again_to_a_publisher_by_its_address_and_to_a_transport_nothing(): void
    {
        $publisher = $this->publisher();
        [, $place] = $this->transport();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);
        $this->assertNull($this->lastListing($publisher)->picture, 'An event with no picture is posted with none.');

        $picture = $this->picture($event, 40, 30);
        $this->announce(HookName::EventChanged, $event, [EventPictures::FIELD]);
        $this->work([$event]);

        $this->assertSame(1, $this->callsOf($publisher, 'change'), 'A new picture is a change of the listing.');
        $handed = $this->lastListing($publisher)->picture;
        $this->assertNotNull($handed);
        $this->assertSame([self::FRONTEND.'/events/'.$event->public_id.'/pictures/'.$picture->public_id, 'image/png', 40, 30], [$handed->address, $handed->mediaType, $handed->width, $handed->height]);
        $this->assertCount(1, $this->outbox->to($place), 'A transport\'s post shows no picture, so it posts nothing for one.');
    }

    public function test_a_class_is_listed_with_its_courses_picture_at_the_classs_address(): void
    {
        $publisher = $this->publisher();
        $facts = $this->ground->membersCourse($this->money(0), 10);
        $class = $this->event('Sewing class', ['courseId' => $facts->id, 'audience' => EventAudience::Everyone, 'registration' => EventRegistration::None, 'prices.member' => null, 'prices.nonmember' => null, 'description' => null]);
        $course = $this->stored(Course::class)->where('public_id', $facts->id)->sole();
        $picture = $this->picture(null, 24, 12, $course);

        $this->announce(HookName::EventPublished, $class);
        $this->work([$class]);

        $handed = $this->lastListing($publisher)->picture;
        $this->assertNotNull($handed);
        $this->assertSame([self::FRONTEND.'/events/'.$class->public_id.'/pictures/'.$picture->public_id, 24, 12], [$handed->address, $handed->width, $handed->height]);
    }

    public function test_an_event_for_members_is_listed_with_no_picture(): void
    {
        $publisher = $this->publisher();
        $members = $this->event('Members social', ['audience' => EventAudience::Members, 'registration' => EventRegistration::None, 'prices.nonmember' => null]);
        $this->picture($members, 8, 8);

        $this->announce(HookName::EventPublished, $members);
        $this->work([$members]);

        $this->assertSame('Members social', $this->lastListing($publisher)->title);
        $this->assertNull($this->lastListing($publisher)->picture);
    }

    public function test_a_listing_that_waits_to_be_posted_by_hand_gives_the_picture_beside_its_words(): void
    {
        $publisher = $this->publisher();
        $this->script->misbehave($publisher->name(), 'post', 'refuse');
        $event = $this->event();
        $bare = $this->event('Bare night');
        $picture = $this->picture($event, 16, 9);
        foreach ([$event, $bare] as $each) {
            $this->announce(HookName::EventPublished, $each);
        }
        $this->work([$event, $bare]);
        [, $admin] = $this->admin();

        $read = $this->callOperation('GET', '/api/v1/managedEvents/'.$event->public_id, headers: $admin)->assertStatus(200);
        $this->assertSame(['address' => self::FRONTEND.'/events/'.$event->public_id.'/pictures/'.$picture->public_id, 'mediaType' => 'image/png', 'width' => 16, 'height' => 9], ApiTestCase::withoutTags($read->json('listings.0.prepared.picture')));
        $this->callOperation('GET', '/api/v1/managedEvents/'.$bare->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('listings.0.prepared.title', 'Bare night')->assertJsonMissingPath('listings.0.prepared.picture');
    }

    /**
     * Give a general event a picture, as the events part sets it, or a course one, as the courses part does.
     *
     * @param  ?Event  $event  The event; null where the course is given one.
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     * @param  ?Course  $course  The course given one; null for the event.
     */
    private function picture(?Event $event, int $width, int $height, ?Course $course = null): EventPicture|CoursePicture
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $file = new \SplTempFileObject;
        $file->fwrite("\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", $width), $height))).$chunk('IEND', ''));
        $file->rewind();
        $set = $course !== null ? $this->app->make(CoursePictures::class)->set($course, $file) : ($event === null ? null : $this->app->make(EventPictures::class)->set($event, $file));
        $this->assertIsArray($set);

        return $set[0];
    }

    /**
     * The last listing a publisher was handed.
     *
     * @param  InstalledPlugin  $publisher  The publisher.
     */
    private function lastListing(InstalledPlugin $publisher): EventListingRequest
    {
        $handed = $this->script->listings[$publisher->name()] ?? [];
        $last = end($handed);
        $this->assertInstanceOf(EventListingRequest::class, $last);

        return $last;
    }
}
