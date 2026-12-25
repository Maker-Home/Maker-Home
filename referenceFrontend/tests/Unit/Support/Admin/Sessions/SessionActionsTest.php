<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Sessions;

use App\ApiClient\Session;
use App\Support\Admin\Sessions\SessionActions;
use PHPUnit\Framework\TestCase;
use Tests\Feature\Admin\Sessions\SessionsScreenTestCase as Answers;

/**
 * Which acts a session offers by its state: a draft published, a published event given its times and never published
 * again, a private one never published, and an ended, canceled or unknown one offering nothing.
 */
final class SessionActionsTest extends TestCase
{
    public function test_a_draft_is_published_given_its_times_canceled_changed_and_started_from(): void
    {
        $actions = self::actions('draft');

        $this->assertSame([true, true, true, true, true], self::offered($actions));
    }

    public function test_a_published_event_is_given_its_times_and_never_published_again(): void
    {
        $actions = self::actions('published');

        $this->assertSame([true, false, true, true, true], self::offered($actions));
    }

    public function test_a_private_event_is_never_published(): void
    {
        $this->assertSame([true, false, true, true, true], self::offered(self::actions('private')));
    }

    public function test_a_canceled_event_and_a_state_this_frontend_does_not_know_offer_nothing(): void
    {
        $this->assertFalse(self::actions('canceled')->any());
        $this->assertFalse(self::actions('withdrawn')->any());
    }

    public function test_an_event_that_has_ended_is_not_moved_published_or_canceled(): void
    {
        $this->assertSame([false, false, false, true, true], self::offered(self::actions('draft', over: true)));
    }

    /**
     * What a session's page offers.
     *
     * @param  string  $state  The state the API answers.
     * @param  bool  $over  Whether it has ended.
     */
    private static function actions(string $state, bool $over = false): SessionActions
    {
        return new SessionActions(Session::fromArray(Answers::managed(['state' => $state], ['over' => $over])));
    }

    /**
     * Each thing offered, in one order: the times, publish, cancel, change, start from.
     *
     * @param  SessionActions  $actions  What is offered.
     * @return list<bool>
     */
    private static function offered(SessionActions $actions): array
    {
        return [$actions->times, $actions->publish, $actions->cancel, $actions->edit, $actions->startFrom];
    }
}
