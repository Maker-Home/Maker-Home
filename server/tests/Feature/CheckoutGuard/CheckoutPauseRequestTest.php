<?php

declare(strict_types=1);

namespace Tests\Feature\CheckoutGuard;

use App\Contracts\Payments\CheckoutAttempt;
use App\Enums\CheckoutGuard\CheckoutGuardState;
use App\Enums\LogContextKey;
use App\Services\CheckoutGuard\CheckoutConditions;
use App\Services\CheckoutGuard\CheckoutPauses;
use App\Support\CheckoutGuard\CheckoutGuardSettings;
use Illuminate\Log\Context\Repository;
use Illuminate\Support\Facades\DB;

/**
 * A pause the guard makes by itself is recorded under the request it was made in (docs/design.md SEC-12,
 * AUD-4, LOG-2), in a process that outlives one request: a worker takes job after job, each with a
 * Context of its own, while the application keeps the guard for the whole process.
 */
final class CheckoutPauseRequestTest extends CheckoutGuardTestCase
{
    public function test_a_pause_in_a_later_job_is_recorded_under_that_jobs_request_and_not_the_first_ones(): void
    {
        $this->settings->set(CheckoutGuardSettings::SOURCE_DECLINES, 1);
        $this->settings->set(CheckoutGuardSettings::CHALLENGE_DECLINES, 2);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 3);
        $spread = fn (int $i): CheckoutAttempt => $this->checkoutAttempt($this->ownEmail());
        $guard = $this->guard();
        $first = $this->ids->next()->value;
        $later = $this->ids->next()->value;

        $this->app->make(Repository::class)->add(LogContextKey::RequestId->value, $first);
        $this->decline(3, $spread);
        $firstPause = $this->app->make(CheckoutConditions::class)->now()->pause;
        $this->assertSame(CheckoutGuardState::Paused, $this->app->make(CheckoutConditions::class)->now()->state);
        $this->asAdmin(fn (): null => $this->app->make(CheckoutPauses::class)->resume());
        $this->travel(2)->minutes();

        // As a worker does between two jobs: a new Context, hydrated from the next job's payload.
        $this->app->forgetScopedInstances();
        $this->app->make(Repository::class)->add(LogContextKey::RequestId->value, $later);
        $this->decline(3, $spread);
        $laterPause = $this->app->make(CheckoutConditions::class)->now()->pause;

        $this->assertSame($guard, $this->guard(), 'One guard is kept for the whole process.');
        $this->assertNotNull($firstPause);
        $this->assertNotNull($laterPause);
        $this->assertNotSame($firstPause->public_id, $laterPause->public_id);
        $this->assertSame($first, $this->pauseRequestId($firstPause->public_id));
        $this->assertSame($later, $this->pauseRequestId($laterPause->public_id), 'The later pause is recorded under its own request.');
    }

    /**
     * The request id the audit trail records a pause's making under.
     *
     * @param  string  $publicId  The pause.
     */
    private function pauseRequestId(string $publicId): ?string
    {
        $requestId = DB::table('audit_entries')->where('record_type', 'checkoutPause')->where('record_public_id', $publicId)->where('action', 'created')->value('request_id');

        return is_string($requestId) ? $requestId : null;
    }
}
