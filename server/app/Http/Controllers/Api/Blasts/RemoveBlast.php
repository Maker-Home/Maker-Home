<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Blasts;

use App\Models\Blasts\Blast;
use App\Services\Announcements\AnnouncementBook;
use App\Services\Blasts\BlastBook;
use App\Services\Blasts\BlastResults;
use App\Support\Refusal;

/**
 * Remove a blast that was never sent (docs/design.md MSG-4, MSG-8): its page offers it before any test. A
 * blast with a message on record, a test among them, is kept, so the record of messages always names the
 * blast each of its messages was.
 */
final readonly class RemoveBlast
{
    /**
     * @param  BlastBook  $blasts  The blasts.
     * @param  BlastResults  $results  Whether a message of it is on record.
     * @param  AnnouncementBook  $announcements  Whether the blast sends an announcement.
     */
    public function __construct(
        private BlastBook $blasts,
        private BlastResults $results,
        private AnnouncementBook $announcements,
    ) {}

    /**
     * Remove it.
     *
     * @param  Blast  $blastId  The blast the path names.
     * @return null|Refusal A refusal with code `blastOfAnnouncement` for a blast that sends an
     *                      announcement, which is kept with it; `alreadySent` once a message of it is on record or its send started.
     */
    public function __invoke(Blast $blastId): ?Refusal
    {
        if ($this->announcements->holds($blastId)) {
            return AnnouncementBook::blastHeld();
        }
        $removed = $this->blasts->remove($blastId, $this->results->anyMessage($blastId));

        return $removed instanceof Refusal ? $removed : null;
    }
}
