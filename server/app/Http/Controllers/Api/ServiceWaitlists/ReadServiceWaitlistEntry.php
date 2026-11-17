<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ServiceWaitlists;

use App\Http\Resources\ServiceWaitlists\ServiceWaitlistEntry;
use App\Models\Services\ServiceWaitlistEntry as ServiceWaitlistEntryRecord;
use App\Services\Services\ServiceWaitlistAnswers;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read an entry on the waitlist of an extra service (docs/design.md SVC-10): a client sent the hook
 * `service.waitlistOffered` reads the entry it names, and a page reads one entry again. Its person's own,
 * the payer's, a household adult's, or any for a role that sees people's accounts; one the caller may not
 * reach is answered not found. Where it stands and its position are worked out now.
 */
final readonly class ReadServiceWaitlistEntry
{
    /**
     * @param  ServiceWaitlistAnswers  $answers  The answer.
     */
    public function __construct(private ServiceWaitlistAnswers $answers) {}

    /**
     * The entry.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  ServiceWaitlistEntryRecord  $serviceWaitlistEntryId  The entry the path names.
     */
    public function __invoke(Request $request, ServiceWaitlistEntryRecord $serviceWaitlistEntryId): ServiceWaitlistEntry
    {
        return $this->answers->one($serviceWaitlistEntryId, Caller::of($request));
    }
}
