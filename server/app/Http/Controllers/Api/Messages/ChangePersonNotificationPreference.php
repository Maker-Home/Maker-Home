<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Requests\Messages\ChangePersonNotificationPreferenceRequest;
use App\Http\Resources\Messages\NotificationPreference;
use App\Models\People\Person;
use App\Services\Notifications\NotificationPreferenceRepository;
use App\Support\Notifications\PersonNotification;
use App\Support\Refusal;

/**
 * Change what a person chose for one notification (docs/design.md NTF-3, MSG-9): the channels they want it
 * on, in the order they want them tried, or none, which switches it off. A notification about the
 * person's own money, registrations, agreements, certifications, security or a closure over a session they
 * teach cannot be switched off, so at least one channel stays on; text is chosen only by a person who
 * consented to texts at their confirmed number. A notice that goes everywhere still does, whatever is chosen (NTF-9).
 */
final readonly class ChangePersonNotificationPreference
{
    /**
     * @param  NotificationPreferenceRepository  $repository  The choices.
     */
    public function __construct(private NotificationPreferenceRepository $repository) {}

    /**
     * Change it.
     *
     * @param  ChangePersonNotificationPreferenceRequest  $request  The channels.
     * @param  Person  $personId  The person the path named.
     * @param  PersonNotification  $notificationKey  The notification the path named, as the person has it.
     * @return NotificationPreference|Refusal A refusal with code `channelNeeded` for none, of a notification
     *                                        that cannot be switched off; `consentNeeded` for text, by a
     *                                        person who may not be texted now; `invalidArgument` for a channel the
     *                                        notification does not go on, or one named twice.
     */
    public function __invoke(ChangePersonNotificationPreferenceRequest $request, Person $personId, PersonNotification $notificationKey): NotificationPreference|Refusal
    {
        $choice = $this->repository->change($personId, $notificationKey->entry, $request->channels());
        if ($choice instanceof Refusal) {
            return $choice;
        }

        return NotificationPreference::of($personId->publicId(), $notificationKey->entry, $choice);
    }
}
