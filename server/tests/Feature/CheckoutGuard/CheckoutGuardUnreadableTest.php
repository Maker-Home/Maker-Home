<?php

declare(strict_types=1);

namespace Tests\Feature\CheckoutGuard;

use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\Payments\CheckoutGuard;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CheckoutGuard\CheckoutGuardState;
use App\Services\Audit\WorkingStore;
use App\Services\CheckoutGuard\CheckoutAttemptCounts;
use App\Services\CheckoutGuard\CheckoutConditions;
use App\Support\Api\CursorPager;
use App\Support\Refusal;
use App\Support\System\NamedConnectionResolver;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;

/**
 * The checkout guard refuses where it cannot tell (docs/design.md SEC-12): while its counts, or its
 * pauses, cannot be read, as while their migration is pending, public checkout is paused and a signed-in
 * payer is answered that payments cannot be taken just now. A connection whose tables carry a prefix that
 * names none reads as a pending migration reads: the database answers that the table does not exist.
 */
final class CheckoutGuardUnreadableTest extends CheckoutGuardTestCase
{
    /** The connection whose every table is missing. */
    private const string UNREADABLE = 'checkoutGuardUnreadable';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $default = (string) config('database.default');
        config(['database.connections.'.self::UNREADABLE => array_merge((array) config('database.connections.'.$default), ['prefix' => 'absent_'])]);
    }

    public function test_while_the_counts_cannot_be_read_public_checkout_is_paused_and_a_payer_is_refused_as_unavailable(): void
    {
        $connection = DB::connection(self::UNREADABLE);
        $this->assertInstanceOf(Connection::class, $connection);
        $this->app->instance(CheckoutAttemptCounts::class, new CheckoutAttemptCounts(
            new WorkingStore(new NamedConnectionResolver($this->app->make(ConnectionResolverInterface::class), self::UNREADABLE)),
            $connection,
            $this->app->make(CursorPager::class),
        ));
        $this->app->forgetInstance(CheckoutGuard::class);

        $condition = $this->app->make(CheckoutConditions::class)->now();
        $this->assertSame(CheckoutGuardState::Paused, $condition->state);
        $this->assertNull($condition->pause);
        $this->assertSame(RefusalCode::CheckoutPaused, $this->refusalOf($this->guard()->mayStart($this->checkoutAttempt($this->ownEmail()), null)));
        $this->assertSame(RefusalCode::Unavailable, $this->refusalOf($this->guard()->mayStart(new CheckoutAttempt($this->ownAddress(), payerPersonId: $this->ids->next()->value), null)));
        $this->callOperation('GET', '/api/v1/checkoutState')->assertStatus(200)->assertJsonPath('state', 'paused');
    }

    public function test_while_the_pauses_cannot_be_read_public_checkout_is_paused(): void
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection(self::UNREADABLE);
        try {
            $condition = $this->app->make(CheckoutConditions::class)->now();
        } finally {
            DB::setDefaultConnection($default);
        }

        $this->assertSame(CheckoutGuardState::Paused, $condition->state);
        $this->assertNull($condition->pause);
    }

    /**
     * The code of a refusal, failing where the answer is none.
     *
     * @param  true|Refusal  $answer  The guard's answer.
     */
    private function refusalOf(true|Refusal $answer): RefusalCode
    {
        $this->assertInstanceOf(Refusal::class, $answer);

        return $answer->code;
    }
}
