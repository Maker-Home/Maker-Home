<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\TextConsents\ReadPersonTextConsent;
use App\Http\Resources\Messages\NotificationTextConsent;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A person's consent to texts as its read gives it, built again under the lock every write of it takes
 * ({@see TextConsentRepository::lock()}), for the check of a write's `If-Match` (docs/design.md API-26, MSG-9). It is
 * named by nothing of its own, so it is registered under its type, `textConsent`, and found by the person the
 * path names: what {@see ReadPersonTextConsent} answers, and nothing to a caller the read's permission does not
 * reach for that person ({@see ReadPermission}), who so drew no version.
 */
final readonly class TextConsentResource implements PathRecordResource
{
    /** The name a write of a person's consent declares its `If-Match` of. */
    public const string NAME = 'textConsent';

    /**
     * @param  TextConsentRepository  $consents  The lock, the wording in force and the consent.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares, for the person.
     */
    public function __construct(
        private TextConsentRepository $consents,
        private ReadPermission $reads,
    ) {}

    /**
     * Take the lock of the person's consent, and answer it as its read would; nothing where the read would refuse
     * the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the person among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?NotificationTextConsent
    {
        $person = $path->records['personId'] ?? null;
        if (! $person instanceof Person || ! $this->reads->isGrantedFor($caller, ReadPersonTextConsent::class, $person)) {
            return null;
        }
        $this->consents->lock($person);

        return NotificationTextConsent::read($person, $this->consents);
    }
}
