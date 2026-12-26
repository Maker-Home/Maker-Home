<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\InstructorPay\PersonEarningState;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Tasks\PersonEarningDetails;

/**
 * What a line of earnings is, as the API gives it on a task of the list of instructor pay
 * (INS-5, INS-6): its session, its amount and its status.
 */
#[Example(['state' => 'waiting'])]
final readonly class TaskPersonEarning
{
    /**
     * @param  Reference  $session  The session's id.
     * @param  Money  $amount  The line's amount, with its sign.
     * @param  PersonEarningState  $state  `waiting` for approval, or `approved` and not paid yet.
     */
    public function __construct(
        #[References('session')] public Reference $session,
        public Money $amount,
        public PersonEarningState $state,
    ) {}

    /**
     * The answer for what a line is.
     *
     * @param  PersonEarningDetails  $facts  What the task list found.
     */
    public static function of(PersonEarningDetails $facts): self
    {
        return new self(Reference::byId($facts->sessionId, $facts->sessionTitle), Money::of($facts->amount), $facts->status);
    }
}
