<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Blasts;

use App\Http\Requests\Blasts\ChangeBlastRequest;
use App\Http\Resources\Blasts\Blast;
use App\Models\Blasts\Blast as BlastRecord;
use App\Services\Announcements\AnnouncementBook;
use App\Services\Blasts\BlastAnswers;
use App\Services\Blasts\BlastBook;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change a draft blast (docs/design.md MSG-4): its name, its versions, its channels, its lists and its
 * shared places, as its page saves them. Once a send is ordered the blast is not changed; a send that has
 * not started is canceled first, which makes the blast a draft again.
 */
final readonly class ChangeBlast
{
    /**
     * @param  BlastBook  $blasts  The blasts.
     * @param  BlastAnswers  $answers  The answer.
     * @param  AnnouncementBook  $announcements  Whether the blast sends an announcement.
     */
    public function __construct(
        private BlastBook $blasts,
        private BlastAnswers $answers,
        private AnnouncementBook $announcements,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeBlastRequest  $request  What changes.
     * @param  BlastRecord  $blastId  The blast the path names.
     * @return Blast|Refusal A refusal with code `blastOfAnnouncement` for a blast that sends an
     *                       announcement; `alreadySent` once a send of it is ordered;
     *                       `unknownReference` naming the field for a list that is not on record or was
     *                       deleted, or a shared place at no transport that posts to one.
     */
    public function __invoke(ChangeBlastRequest $request, BlastRecord $blastId): Blast|Refusal
    {
        if ($this->announcements->holds($blastId)) {
            return AnnouncementBook::blastHeld();
        }
        $blast = $this->blasts->change($blastId, $request->change());

        return $blast instanceof Refusal ? $blast : $this->answers->one($blast, Caller::of($request));
    }
}
