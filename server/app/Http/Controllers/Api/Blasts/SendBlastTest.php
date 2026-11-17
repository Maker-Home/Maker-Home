<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Blasts;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Blasts\SendBlastTestRequest;
use App\Models\Blasts\Blast;
use App\Services\Blasts\BlastTests;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Send one version of a blast to the caller, and to nobody else, as its recipients will get it
 * (docs/design.md MSG-4, D201, R81): its page's "Send yourself a test". The long version goes by email; the
 * short one by text where the caller may be texted, and otherwise as a chat message to them. A repeat with
 * the same idempotency key is answered as the first and sends nothing (API-4). The message is recorded on
 * the caller's own page, marked as a test of the blast, and counts toward no cap and no result. A test
 * that could not be sent is answered with the refusal the send gave, never as sent.
 */
final readonly class SendBlastTest
{
    /**
     * @param  BlastTests  $tests  Sends it.
     * @param  PersonRecords  $people  The caller's own record.
     */
    public function __construct(
        private BlastTests $tests,
        private PersonRecords $people,
    ) {}

    /**
     * Send it.
     *
     * @param  SendBlastTestRequest  $request  The version.
     * @param  Blast  $blastId  The blast the path names.
     * @return null|Refusal A refusal with code `malformed` for a version not written yet;
     *                      `noWorkingChannel` when the caller has no working address on a channel that
     *                      carries the version, which a caller with no person never has, or no transport
     *                      carries it; `unavailable` when the transport could not take it now.
     */
    public function __invoke(SendBlastTestRequest $request, Blast $blastId): ?Refusal
    {
        $personId = Caller::of($request)->personId;
        $admin = $personId === null ? null : $this->people->find($personId->value);
        if ($admin === null) {
            return new Refusal(RefusalCode::NoWorkingChannel, 'You have no working address on a channel that carries this version.', 'Only a person has addresses; this caller has none.');
        }
        $sent = $this->tests->send($blastId, $admin, $request->version());

        return $sent instanceof Refusal ? $sent : null;
    }
}
