<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Blasts;

use App\Http\Requests\Blasts\SendBlastRequest;
use App\Http\Resources\Blasts\Blast;
use App\Models\Blasts\Blast as BlastRecord;
use App\Services\Announcements\AnnouncementBook;
use App\Services\Blasts\BlastAnswers;
use App\Services\Blasts\BlastSendOrders;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Set a blast's send, now or at a set time, or move it until it starts (docs/design.md MSG-4, MSG-5, MSG-7,
 * API-10): its page's "Send now" and Schedule. The send is carried out afterwards, at the pace the
 * transports allow, and the answer is the blast, whose status and results follow it. Who it goes to is
 * worked out once, when it starts. The caller must hold the permission to send for every list of the
 * blast, so a holding limited to one list sends to that list alone and posts to no shared place, and must
 * have confirmed it is them a little while ago. Sent again, it sets the same send; once the send started it is refused.
 *
 * An integration key given the permission orders a send as an admin does, and the blast records the key as
 * who ordered it (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class SendBlast
{
    /**
     * @param  BlastSendOrders  $orders  Judges and orders the send.
     * @param  BlastAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who orders it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the blast keeps the key yet.
     * @param  AnnouncementBook  $announcements  Whether the blast sends an announcement.
     */
    public function __construct(
        private BlastSendOrders $orders,
        private BlastAnswers $answers,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private AnnouncementBook $announcements,
    ) {}

    /**
     * Set it.
     *
     * @param  SendBlastRequest  $request  When.
     * @param  BlastRecord  $blastId  The blast the path names.
     * @return Blast|Refusal A refusal with code `blastOfAnnouncement` for a blast that sends an
     *                       announcement; `alreadySent` once its send started; `permissionMissing`
     *                       where the blast was changed, as the send was set, to go beyond what the caller
     *                       may send to; `malformed` for a blast with no list or no channel, a channel
     *                       without its version, a post with no place, or a time that has passed;
     *                       `inChargeElsewhere` for a list the import source is still in charge of;
     *                       `settingsNeeded` naming each setting of the system an email needs that is
     *                       empty; `noWorkingChannel` for a channel no transport in use carries now;
     *                       `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(SendBlastRequest $request, BlastRecord $blastId): Blast|Refusal
    {
        if ($this->announcements->holds($blastId)) {
            return AnnouncementBook::blastHeld();
        }
        $caller = Caller::of($request);
        $orderedBy = $this->actors->of($caller);
        if ($orderedBy === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($orderedBy, 'send blasts', ['blasts.ordered_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $blast = $this->orders->order($blastId, $request->sendAt(), $caller, $orderedBy);

        return $blast instanceof Refusal ? $blast : $this->answers->one($blast, $caller);
    }
}
