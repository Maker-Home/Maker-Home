<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Models\Courses\CoursePicture;
use App\Models\Events\Event;
use App\Models\Events\EventPicture;
use App\Services\Events\EventPictures;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;

/**
 * Read any event's picture, as the file, a draft's and a private event's included (docs/design.md ADM-1,
 * EVT-38, SEC-17): for the admins who read every event. A class's is its course's. A picture that is not
 * the event's now, one replaced or removed among them, is not found.
 */
final readonly class ReadManagedEventPicture
{
    /**
     * @param  EventPictures  $pictures  Gives the picture.
     */
    public function __construct(private EventPictures $pictures) {}

    /**
     * The picture.
     *
     * @param  Event  $eventId  The event the path names, which the picture's path is resolved under.
     * @param  EventPicture|CoursePicture  $eventPictureId  Its picture the path names: a general event's
     *                                                      own, or a class's course's.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the picture's file is gone;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(Event $eventId, EventPicture|CoursePicture $eventPictureId): StoredFileDownload|Refusal
    {
        return $this->pictures->download($eventPictureId);
    }
}
