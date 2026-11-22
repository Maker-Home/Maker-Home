<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Services\SignInPages\SignIns;
use App\Support\Database\TransactionTry;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;

/**
 * A browser signed out inside the try of an API write (docs/design.md API-28, S-21): its session and Laravel's
 * guard change in memory, which a rollback does not undo, so a deadlock after it is never run again.
 */
final class SignOutRunAgainTest extends SignInTestCase
{
    public function test_a_sign_out_marks_its_try_as_one_never_run_again(): void
    {
        $tries = $this->app->make(TransactionTry::class);
        $deadlock = new \PDOException('SQLSTATE[40P01]: the test\'s failure on purpose');
        $deadlock->errorInfo = ['40P01', 7, 'the test\'s failure on purpose'];
        $request = Request::create('/api/v1/frontendSignIns/signOuts', 'POST');
        $request->setLaravelSession($this->app->make(SessionManager::class)->driver());
        $tries->begin(1);
        try {
            $this->assertTrue($tries->runsAgainAfter($deadlock));

            $this->app->make(SignIns::class)->signOut($request);

            $this->assertFalse($tries->runsAgainAfter($deadlock));
        } finally {
            $tries->end();
        }
    }
}
