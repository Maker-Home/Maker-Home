<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\SignIn\SecondFactorStep;
use App\Services\SecondFactorPages\SecondFactorPagesStep;
use Illuminate\Support\ServiceProvider;

/**
 * The second factor's pages (docs/design.md API-13, SEC-2, SEC-21, SEC-59, SEC-61, OPS-31, D117, D170):
 * the step after the first factor, in a sign-in, a fresh proof and before a change on the security page,
 * and the pages where a person sets up and removes their second factors. Their routes are
 * `routes/signIn/secondFactor.php`, in the sign-in pages' own group, and their one script is
 * `public/assets/signIn/passkey.js`.
 *
 * The part binds the step after the first factor that the sign-in pages ask ({@see SecondFactorStep}),
 * made afresh wherever it is asked for, since it holds nothing of its own.
 */
final class SecondFactorPagesServiceProvider extends ServiceProvider
{
    /**
     * Bind the step.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->bind(SecondFactorStep::class, SecondFactorPagesStep::class);
    }
}
