<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Models\Notifications\NotificationPreference as NotificationPreferenceRecord;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\Notifications\NotificationEntry;
use App\Support\PublicId;

/**
 * What a person chose for one notification, as the API gives it (NTF-3, NTF-9, POR-9): the
 * group a person finds it under, the channels the notification may go on, whether the person may switch
 * it off, whether it goes on every channel whatever was chosen, and the person's choice: whether they want
 * it, and the channels in the order they want them tried. Where they made no choice, the choice read is the
 * notification's own: wanted, on its own channels in its own order.
 */
#[Example(['notificationKey' => 'registrationConfirmed', 'group' => 'classesAndEvents', 'channels' => ['email', 'chatDirectMessage'], 'canBeTurnedOff' => true, 'everywhere' => false, 'chosen' => true, 'wanted' => true, 'chosenChannels' => ['email']])]
final readonly class NotificationPreference implements PersonRecordResource
{
    /**
     * @param  PublicId  $personId  Whose choice it is; not a field.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     * @param  NotificationGroup  $group  The group a person finds it under where they choose how they are told, as the notification's part declares it by what the notice is about; a notice to a role is in its part's group.
     * @param  list<Channel>  $channels  The channels the notification may go on, in its own order.
     * @param  bool  $canBeTurnedOff  Whether the person may switch it off entirely; where not, at least one channel stays on (NTF-3).
     * @param  bool  $everywhere  Whether it goes on every channel the person has, whatever they chose (NTF-9).
     * @param  bool  $chosen  Whether the person made a choice; false where the notification's own is read.
     * @param  bool  $wanted  Whether they want it.
     * @param  list<Channel>  $chosenChannels  The channels they want it on, in the order they want them tried; empty where it is not wanted.
     */
    public function __construct(
        private PublicId $personId,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public string $notificationKey,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public NotificationGroup $group,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public array $channels,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public bool $canBeTurnedOff,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public bool $everywhere,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public bool $chosen,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public bool $wanted,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public array $chosenChannels,
    ) {}

    /**
     * The answer for one notification and the person's choice of it.
     *
     * @param  PublicId  $personId  Whose choice it is.
     * @param  NotificationEntry  $entry  The notification.
     * @param  ?NotificationPreferenceRecord  $choice  Their choice; null where they made none.
     *
     * @throws \LogicException For a notification to a destination, which nobody chooses for.
     */
    public static function of(PublicId $personId, NotificationEntry $entry, ?NotificationPreferenceRecord $choice): self
    {
        $chosenChannels = $choice === null ? $entry->channels : array_values(array_filter($choice->chosenChannels(), $entry->uses(...)));

        $group = $entry->group ?? throw new \LogicException("The notification {$entry->key} is posted to a destination, and nobody chooses for it.");

        return new self($personId, $entry->key, $group, $entry->channels, $entry->canBeTurnedOff, $entry->everywhere, $choice !== null, $choice === null || $choice->isWanted(), $chosenChannels);
    }

    /**
     * The person whose choice it is.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
