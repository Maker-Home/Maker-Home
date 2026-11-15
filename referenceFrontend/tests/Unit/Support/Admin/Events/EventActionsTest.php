<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Events;

use App\ApiClient\ManagedEvent;
use App\Support\Admin\Events\EventActions;
use PHPUnit\Framework\TestCase;
use Tests\Feature\Admin\Events\EventsScreenTestCase as Answers;

final class EventActionsTest extends TestCase
{
    public function test_a_draft_is_published_given_its_times_canceled_repeated_changed_and_started_from(): void
    {
        $actions = self::actions('draft');

        $this->assertSame([true, true, false, true, true, true, true], self::offered($actions));
    }

    public function test_a_published_event_is_moved_with_a_reason_and_never_published_again(): void
    {
        $actions = self::actions('published');

        $this->assertSame([true, false, true, true, true, true, true], self::offered($actions));
    }

    public function test_a_private_event_is_never_published(): void
    {
        $this->assertSame([true, false, false, true, true, true, true], self::offered(self::actions('private')));
    }

    public function test_a_canceled_event_and_a_state_this_frontend_does_not_know_offer_nothing(): void
    {
        $this->assertFalse(self::actions('canceled')->any());
        $this->assertFalse(self::actions('withdrawn')->any());
    }

    public function test_an_event_whose_last_meeting_ended_is_not_moved_published_or_canceled(): void
    {
        $this->assertSame([false, false, false, false, true, true, true], self::offered(self::actions('draft', over: true)));
    }

    public function test_nothing_is_offered_to_a_person_who_may_not_manage_events(): void
    {
        $this->assertFalse(self::actions('draft', manage: false)->any());
    }

    /**
     * What an event's page offers.
     *
     * @param  string  $state  The state the API answers.
     * @param  bool  $over  Whether its last meeting has ended.
     * @param  bool  $manage  Whether the person may manage events.
     */
    private static function actions(string $state, bool $over = false, bool $manage = true): EventActions
    {
        return new EventActions(ManagedEvent::fromArray(Answers::managed(['state' => $state], ['over' => $over])), $manage);
    }

    /**
     * Each thing offered, in one order: the times, publish, whether the times are a move, cancel, change,
     * repeat, start from.
     *
     * @param  EventActions  $actions  What is offered.
     * @return list<bool>
     */
    private static function offered(EventActions $actions): array
    {
        return [$actions->meetings, $actions->publish, $actions->isMove, $actions->cancel, $actions->edit, $actions->repeat, $actions->startFrom];
    }
}
