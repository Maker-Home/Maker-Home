<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Blasts;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Blasts\SendBlastTestRequest;
use App\Models\Blasts\Blast;
use App\Services\Blasts\BlastTests;
use App\Services\Notifications\TestRecipients;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Send one version of a blast to the caller, and to nobody else, as its recipients will get it
 * (docs/design.md MSG-4, D201, R81): its page's "Send yourself a test". The long version goes by email; the
 * short one by text where the caller may be texted, and otherwise as a chat message to them. A repeat with
 * the same idempotency key is answered as the first and sends nothing (API-4). The message is recorded on
 * the caller's own page, marked as a test of the blast, and counts toward no cap and no result. A test
 * that could not be sent is answered with the refusal the send gave, never as sent. It goes instead to the
 * person `toPersonId` names, to their own addresses, where the caller may see them and may send blasts; a
 * key that calls alone names the person, since it has no address (API-22). Nothing goes to an address typed into the call.
 */
final readonly class SendBlastTest
{
    /**
     * @param  BlastTests  $tests  Sends it.
     * @param  TestRecipients  $recipients  Whom it goes to: the caller, or the person named.
     */
    public function __construct(
        private BlastTests $tests,
        private TestRecipients $recipients,
    ) {}

    /**
     * Send it.
     *
     * @param  SendBlastTestRequest  $request  The version, and whom it goes to.
     * @param  Blast  $blastId  The blast the path names.
     * @return null|Refusal A refusal with code `malformed` for a version not written yet, or naming
     *                      `toPersonId` where nobody is named and no person calls; `unknownReference` naming
     *                      `toPersonId` for a person the caller may not see; `permissionMissing` for another
     *                      person named by a caller who may not send blasts;
     *                      `noWorkingChannel` when the caller has no working address on a channel that
     *                      carries the version, which a caller with no person never has, or no transport
     *                      carries it; `unavailable` when the transport could not take it now.
     */
    public function __invoke(SendBlastTestRequest $request, Blast $blastId): ?Refusal
    {
        $to = $this->recipients->of(Caller::of($request), $request->toPersonId(), Permission::MessagesBlastSend);
        if ($to instanceof Refusal) {
            return $to;
        }
        $sent = $this->tests->send($blastId, $to, $request->version());

        return $sent instanceof Refusal ? $sent : null;
    }
}
