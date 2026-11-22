<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Blasts;

use App\Http\Resources\Blasts\Blast;
use App\Models\Blasts\Blast as BlastRecord;
use App\Services\Announcements\AnnouncementBook;
use App\Services\Blasts\BlastAnswers;
use App\Services\Blasts\BlastBook;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Cancel a blast's send (docs/design.md MSG-4): its page's "Cancel send". Before the send starts the blast
 * is a draft again, and can be changed; once it started, nothing not handed over yet is sent, and the blast
 * reads canceled. Sent again, it changes nothing more.
 */
final readonly class CancelBlastSend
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
     * Cancel it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  BlastRecord  $blastId  The blast the path names.
     * @return Blast|Refusal A refusal with code `blastOfAnnouncement` for a blast that sends an
     *                       announcement; `alreadySent` once its send finished.
     */
    public function __invoke(Request $request, BlastRecord $blastId): Blast|Refusal
    {
        if ($this->announcements->holds($blastId)) {
            return AnnouncementBook::blastHeld();
        }
        $blast = $this->blasts->cancelSend($blastId);

        return $blast instanceof Refusal ? $blast : $this->answers->one($blast, Caller::of($request));
    }
}
