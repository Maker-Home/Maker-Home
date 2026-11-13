<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use Laravel\Passport\PassportServiceProvider;

/**
 * Passport's own service provider, registered by the sign-in part's and never found by package discovery
 * (docs/design.md D167, SEC-4, SEC-64): the library is used narrowly, so its console commands are not
 * offered. `passport:keys` would write an unsealed key file, `passport:client` a client registered
 * outside the part's own ways, and `passport:purge` would delete the used renewal values the reuse
 * check reads.
 */
final class PassportWithoutCommands extends PassportServiceProvider
{
    /**
     * Offer none of the library's commands.
     */
    #[\Override]
    protected function registerCommands(): void {}
}
