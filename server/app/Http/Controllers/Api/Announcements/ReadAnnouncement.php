<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Announcements;

use App\Http\Resources\Announcements\Announcement as AnnouncementAnswer;
use App\Models\Announcements\Announcement;
use App\Services\Announcements\AnnouncementAnswers;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read an announcement (docs/design.md MSG-12): the admin's page of one, and its own address from a home.
 * Anyone may call it. A visitor reads a current announcement shown to everyone on the website; anyone signed
 * in reads any current one; a caller who reads every broadcast reads every one, scheduled and ended among them,
 * and is given who posted it, its broadcast and when it was retired. Any other is not found.
 */
final readonly class ReadAnnouncement
{
    /**
     * @param  AnnouncementAnswers  $answers  Who reads it, and the answer.
     */
    public function __construct(private AnnouncementAnswers $answers) {}

    /**
     * The announcement.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Announcement  $announcementId  The announcement the path names.
     * @return AnnouncementAnswer|Refusal A refusal with code `notFound` for one the caller may not read.
     */
    public function __invoke(Request $request, Announcement $announcementId): AnnouncementAnswer|Refusal
    {
        $caller = Caller::of($request);
        $readsAll = $this->answers->readsAll($caller);
        if (! $this->answers->reads($announcementId, $caller->isSomebody(AddressFacts::of($request)), $readsAll)) {
            return StandardRefusals::notFound();
        }

        return $this->answers->of([$announcementId], $caller, $readsAll)[0];
    }
}
