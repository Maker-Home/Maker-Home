<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Contracts\Notifications\SequenceReceivers;

/**
 * A notification that is a series of steps over days, each on more channels than the last (docs/design.md
 * NTF-4, PAY-23), as the part it belongs to declares it in {@see NotificationSequences}: its key, who its
 * steps tell about the record it is about, and its default steps. The steps are a structured setting of
 * their own, so an admin can change the days and the channels (decision 34); its name is made from the
 * key ({@see settingName()}).
 *
 * Each step sends a notification of the catalogue that names the check that its reason still holds, as
 * any notice sent later than what caused it does: a step whose reason no longer holds for anyone is not
 * sent, and no later step is.
 */
final readonly class NotificationSequence
{
    /** The most steps a sequence has. */
    public const int MOST_STEPS = 20;

    /** The most days after its start a step is due. */
    public const int MOST_DAYS = 366;

    /**
     * @param  string  $key  Its key, of the shape a notification's key has.
     * @param  class-string<SequenceReceivers>  $receivers  Who its steps tell.
     * @param  list<SequenceStep>  $defaultSteps  Its steps until an admin changes them.
     *
     * @throws \InvalidArgumentException When the key is not of a key's shape, or it has no step.
     */
    public function __construct(
        public string $key,
        public string $receivers,
        public array $defaultSteps,
    ) {
        if (preg_match(NotificationEntry::KEY_PATTERN, $key) !== 1 || strlen($key) > NotificationEntry::KEY_MAX_LENGTH) {
            throw new \InvalidArgumentException("The sequence key {$key} is not of a notification key's shape.");
        }
        if ($defaultSteps === []) {
            throw new \InvalidArgumentException("The sequence {$key} has at least one step.");
        }
    }

    /**
     * The name of the structured setting that holds its steps: `sequenceSteps` and the key's parts, each
     * with a capital first letter.
     */
    public function settingName(): string
    {
        return 'sequenceSteps'.implode('', array_map(ucfirst(...), explode('.', $this->key)));
    }

    /**
     * Its default steps as the setting holds them.
     *
     * @return list<array{afterDays: int, notification: string, channels: list<string>}>
     */
    public function defaultSetting(): array
    {
        return array_map(static fn (SequenceStep $step): array => $step->toSetting(), $this->defaultSteps);
    }
}
