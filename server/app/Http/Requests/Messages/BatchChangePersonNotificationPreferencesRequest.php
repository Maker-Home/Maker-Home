<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Enums\Notifications\Channel;
use App\Http\Requests\ApiRequest;
use App\Support\Api\RecordTag;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Notifications\NotificationEntry;
use Illuminate\Validation\Rule;

/**
 * The input of changing what a person chose for several notifications at once (docs/design.md NTF-3,
 * POR-9): for each, its key, the version tag of the choice as the list of the person's choices gave it,
 * and the channels wanted, as one change of one choice takes them. Each request of the batch is one change,
 * as Google's guide has a batch carry its requests (AIP-234).
 */
#[Describes('The changes, each notification named once: every one is made, or none is.', field: 'changes')]
#[Describes('The key of a notification the person chooses for, as the list of their choices gives it.', field: 'changes.*.notificationKey')]
#[Describes('The version tag of the choice as the list of the person\'s choices gave it: a choice changed since is refused `changedSinceRead`, and nothing is written.', field: 'changes.*.etag')]
#[Describes('The channels the person wants the notification on, in the order they want them tried, each one the notification goes on and each named once; an empty list switches it off, which a notification that cannot be switched off refuses, and text needs the person\'s consent to texts first.', field: 'changes.*.channels')]
#[Example(['changes' => [['notificationKey' => 'program.teacherNeeded', 'etag' => '"l3f2a9c41d07b6e58a1c9d2e4f6a8b0c1"', 'channels' => []], ['notificationKey' => 'events.registered', 'etag' => '"l9b0c1d2e3f4a5b6c7d8e9f0a1b2c3d4e"', 'channels' => ['email']]]])]
final class BatchChangePersonNotificationPreferencesRequest extends ApiRequest
{
    /** The most changes one batch carries, which every notification there is today fits. */
    public const int MOST_CHANGES = 200;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'changes' => ['required', 'list', 'min:1', 'max:'.self::MOST_CHANGES],
            'changes.*' => ['array'],
            'changes.*.notificationKey' => ['required', 'string', 'max:'.NotificationEntry::KEY_MAX_LENGTH, 'regex:'.NotificationEntry::KEY_PATTERN],
            'changes.*.etag' => ['required', 'string', 'regex:/'.RecordTag::PATTERN.'/'],
            'changes.*.channels' => ['present', 'list', 'max:'.count(Channel::cases())],
            'changes.*.channels.*' => [Rule::enum(Channel::class)],
        ];
    }

    /**
     * The changes, in the order sent.
     *
     * @return list<array{notificationKey: string, etag: string, channels: list<Channel>}>
     */
    public function changes(): array
    {
        $changes = [];
        $sent = $this->validated('changes');
        foreach (is_array($sent) ? $sent : [] as $change) {
            $change = is_array($change) ? $change : [];
            $channels = is_array($change['channels'] ?? null) ? $change['channels'] : [];
            $changes[] = [
                'notificationKey' => is_string($change['notificationKey'] ?? null) ? $change['notificationKey'] : '',
                'etag' => is_string($change['etag'] ?? null) ? $change['etag'] : '',
                'channels' => array_values(array_map(static fn (mixed $value): Channel => Channel::from(is_string($value) ? $value : ''), $channels)),
            ];
        }

        return $changes;
    }
}
