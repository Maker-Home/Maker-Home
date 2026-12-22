<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Contracts\SettingsReader;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;

/**
 * The sequences of notifications (docs/design.md NTF-4, decision 34): each part declares its own from its
 * service provider's `boot()`, and nowhere else.
 *
 *     $this->app->make(NotificationSequences::class)->declare(new NotificationSequence(...));
 *
 * Declaring one declares the structured setting its steps are kept in, with its default steps, and the
 * check every value written to it must pass ({@see problem()}): one to twenty steps, the steps due after the
 * start first, each due no sooner than the one before, then the steps due before the anchor, which only a
 * sequence anchored to a day of its record may have, each due no sooner than the one before among them, each
 * sending a notification of the catalogue that tells people one by one and
 * names the check that its reason still holds, on channels of that notification's own. Once every part
 * has booted, the notifications part holds each default to the same check, so a sequence that names a
 * notification nobody declared stops the application at its start. One per process, bound as a
 * singleton.
 */
final class NotificationSequences
{
    /** @var array<string, NotificationSequence> The sequences, by key. */
    private array $sequences = [];

    /**
     * @param  NotificationCatalogue  $catalogue  The notifications the steps send.
     * @param  SettingDeclarations  $settings  Where each sequence's setting is declared.
     * @param  SettingChecks  $checks  Where its check is registered.
     */
    public function __construct(
        private readonly NotificationCatalogue $catalogue,
        private readonly SettingDeclarations $settings,
        private readonly SettingChecks $checks,
    ) {}

    /**
     * Declare one sequence, with the setting its steps are kept in.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     * @param  SettingGroup  $group  The group of the admin screens its setting is listed under.
     *
     * @throws \LogicException When its key is declared already.
     */
    public function declare(NotificationSequence $sequence, SettingGroup $group): void
    {
        if (isset($this->sequences[$sequence->key])) {
            throw new \LogicException("The sequence {$sequence->key} is declared twice.");
        }
        $this->sequences[$sequence->key] = $sequence;
        $this->settings->declare(new SettingDeclaration($sequence->settingName(), SettingType::Structured, $sequence->defaultSetting()), $group);
        $this->checks->add($sequence->settingName(), fn (string|int|bool|array $value): ?string => $this->problem($value, $sequence->anchored));
    }

    /**
     * One sequence, by key; null for a key nothing declared.
     *
     * @param  string  $key  The key.
     */
    public function find(string $key): ?NotificationSequence
    {
        return $this->sequences[$key] ?? null;
    }

    /**
     * Every sequence, in key order.
     *
     * @return list<NotificationSequence>
     */
    public function all(): array
    {
        $sequences = $this->sequences;
        ksort($sequences, SORT_STRING);

        return array_values($sequences);
    }

    /**
     * A sequence's steps as its setting holds them now.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     * @param  SettingsReader  $settings  The settings.
     * @return list<SequenceStep>
     *
     * @throws \LogicException When the setting holds what its check refuses, which only a write around
     *                         the settings store gives.
     */
    public function stepsOf(NotificationSequence $sequence, SettingsReader $settings): array
    {
        $steps = [];
        foreach ($settings->structured($sequence->settingName()) as $value) {
            $step = SequenceStep::fromSetting($value);
            if (is_string($step)) {
                throw new \LogicException("The steps of the sequence {$sequence->key} are not steps: {$step}");
            }
            $steps[] = $step;
        }

        return $steps;
    }

    /**
     * What is wrong with the default steps of every sequence, one line each; empty when nothing is.
     *
     * @return list<string>
     */
    public function defaultProblems(): array
    {
        $problems = [];
        foreach ($this->all() as $sequence) {
            $problem = $this->problem($sequence->defaultSetting(), $sequence->anchored);
            if ($problem !== null) {
                $problems[] = "The sequence {$sequence->key}: {$problem}";
            }
        }

        return $problems;
    }

    /**
     * What is wrong with a value of a sequence's setting, or null when nothing is.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     * @param  bool  $anchored  Whether the sequence is anchored to a day of its record, so a step may be due before it.
     */
    public function problem(string|int|bool|array $value, bool $anchored = false): ?string
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > NotificationSequence::MOST_STEPS) {
            return 'The steps are a list of one to '.NotificationSequence::MOST_STEPS.' steps.';
        }
        $lastAfter = 0;
        $lastBefore = null;
        foreach ($value as $number => $item) {
            $step = SequenceStep::fromSetting($item);
            if (is_string($step)) {
                return "Step {$number}: {$step}";
            }
            if ($step->beforeDays !== null) {
                if (! $anchored) {
                    return "Step {$number} is due some days before an anchor, which this sequence is not started with.";
                }
                if ($lastBefore !== null && $step->beforeDays > $lastBefore) {
                    return "Step {$number} is due before the step that comes before it.";
                }
                $lastBefore = $step->beforeDays;
            } else {
                if ($lastBefore !== null) {
                    return "Step {$number} is due some days after the start and follows a step due before the anchor: the steps due after the start come first.";
                }
                if (($step->afterDays ?? 0) < $lastAfter) {
                    return "Step {$number} is due before the step that comes before it.";
                }
                $lastAfter = $step->afterDays ?? 0;
            }
            $entry = $this->catalogue->find($step->notificationKey);
            if ($entry === null || ! $entry->audience->isPersonal()) {
                return "Step {$number} sends {$step->notificationKey}, which is no notification that tells people one by one.";
            }
            if ($entry->reason === null) {
                return "Step {$number} sends {$step->notificationKey}, which names no check that its reason still holds (NTF-4).";
            }
            foreach ($step->channels as $channel) {
                if (! $entry->uses($channel)) {
                    return "Step {$number} goes on {$channel->value}, which {$step->notificationKey} does not go on.";
                }
            }
        }

        return null;
    }
}
