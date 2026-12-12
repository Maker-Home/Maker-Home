<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Requests\Messages\BatchChangePersonNotificationPreferencesRequest;
use App\Http\Resources\Messages\NotificationPreference;
use App\Http\Resources\Messages\NotificationPreferenceChanges;
use App\Models\Notifications\NotificationPreference as NotificationPreferenceRecord;
use App\Models\People\Person;
use App\Services\Notifications\NotificationPreferenceRepository;
use App\Services\Notifications\PersonalNotificationListing;
use App\Support\Api\Caller;
use App\Support\Api\RecordTag;
use App\Support\Api\ResponseWriter;
use App\Support\Api\StandardRefusals;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Change what a person chose for several notifications at once (docs/design.md NTF-3, POR-9, MSG-9): for
 * each, the channels they want it on, in the order they want them tried, or none, which switches it off,
 * as a change of one choice takes them. A client calls it where one press sets a group of notifications, as
 * the member's Notifications page does for a group's switch or one of its channels. Every change is made,
 * or none is: each is held to the rules of a change of one choice, and to the version tag of the choice as
 * the list of the person's choices gave it, before anything is written, under the one lock of the person's
 * choices. Each request of the batch carries its own tag in its body, so the call takes no `If-Match`
 * (AIP-234). A notification the list does not give the person, a notice to a role they are not told among
 * them, is refused as one that is not there.
 */
final readonly class BatchChangePersonNotificationPreferences
{
    /**
     * @param  NotificationPreferenceRepository  $repository  The choices.
     * @param  PersonalNotificationListing  $listing  The notifications the person chooses for.
     * @param  ResponseWriter  $writer  The version tag of a choice as the caller is given it.
     */
    public function __construct(
        private NotificationPreferenceRepository $repository,
        private PersonalNotificationListing $listing,
        private ResponseWriter $writer,
    ) {}

    /**
     * Change them.
     *
     * @param  BatchChangePersonNotificationPreferencesRequest  $request  The changes.
     * @param  Person  $personId  The person the path named.
     * @return NotificationPreferenceChanges|Refusal A refusal with code `changedSinceRead` for a choice changed since its
     *                                               tag was read; `channelNeeded` for none, of a notification that
     *                                               cannot be switched off; `consentNeeded` for text, by a person
     *                                               who may not be texted now; `invalidArgument` for a notification the
     *                                               person does not choose for, one named twice, or a channel the notification does not go on or named twice.
     */
    public function __invoke(BatchChangePersonNotificationPreferencesRequest $request, Person $personId): NotificationPreferenceChanges|Refusal
    {
        $listed = [];
        foreach ($this->listing->of($personId) as $entry) {
            $listed[$entry->key] = $entry;
        }
        $this->repository->lock($personId);
        $choices = $this->repository->choicesOf($personId);
        $owner = $personId->publicId();
        $changes = [];
        foreach ($request->changes() as $at => $change) {
            $entry = $listed[$change['notificationKey']] ?? null;
            if ($entry === null || isset($changes[$entry->key])) {
                return StandardRefusals::invalidArgument(["changes.{$at}.notificationKey" => 'Each notification is one the person chooses for, named once.']);
            }
            $refusal = $this->staleRefusal($request, $change['etag'], NotificationPreference::of($owner, $entry, $choices[$entry->key] ?? null));
            if ($refusal !== null) {
                return $refusal;
            }
            $changes[$entry->key] = [$entry, $change['channels']];
        }
        $written = $this->repository->changeMany($personId, array_values($changes), 'changes');
        if ($written instanceof Refusal) {
            return $written;
        }

        return new NotificationPreferenceChanges(array_map(
            static fn (NotificationEntry $entry, NotificationPreferenceRecord $choice): NotificationPreference => NotificationPreference::of($owner, $entry, $choice),
            array_map(static fn (array $change): NotificationEntry => $change[0], array_values($changes)),
            $written,
        ));
    }

    /**
     * Why one change may not be made for its tag, of the form its rules hold it to: one the choice has moved past
     * as the caller reads it now; null where it is the choice's tag.
     *
     * @param  Request  $request  The request, which carries who calls.
     * @param  string  $sent  The tag the change carries.
     * @param  NotificationPreference  $now  The choice as the list would give it now.
     */
    private function staleRefusal(Request $request, string $sent, NotificationPreference $now): ?Refusal
    {
        $tag = $this->writer->tagOf($now, Caller::of($request), RecordTag::isRowTag($sent));

        return $tag === null || hash_equals($tag, $sent) ? null : StandardRefusals::changedSinceRead();
    }
}
