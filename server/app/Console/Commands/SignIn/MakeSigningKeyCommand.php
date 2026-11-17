<?php

declare(strict_types=1);

namespace App\Console\Commands\SignIn;

use App\Services\SignIn\SigningKeys;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Makes the key pair that signs people's tokens, or replaces it (docs/design.md API-15, SEC-29, SEC-64):
 * what `mh db install` runs, and the one-step response of replacing the pair.
 *
 * Without `--replace` it makes a pair only where none is in place, so an install run again changes
 * nothing; a pair sealed under a retired master key is sealed again under the current one. With
 * `--replace` it makes a new pair whatever is there: every token and every personal token stops at
 * once, sign-in sessions go on, clients renew, and members make their personal tokens again. The
 * pair is never printed.
 *
 *     mh signIn make-signing-key
 *     mh signIn make-signing-key --replace
 */
#[Signature('mh:signIn:make-signing-key
    {--replace : Replace the pair in place; every token and personal access token stops working immediately}')]
#[Description('Create the key pair that signs people\'s tokens, or replace it')]
final class MakeSigningKeyCommand extends Command
{
    /**
     * Make or replace the pair.
     *
     * @param  SigningKeys  $keys  The pair.
     */
    public function handle(SigningKeys $keys): int
    {
        if ($this->option('replace') === true) {
            $keys->make();
            $this->info('A new token signing key pair is in place. Every token and every personal token issued before it stops now; sign-in sessions go on, clients renew, and members make their personal tokens again.');

            return self::SUCCESS;
        }
        if ($keys->exist()) {
            if ($keys->needsResealing()) {
                $keys->reseal();
                $this->info('The token signing key pair was sealed again under the current master key.');

                return self::SUCCESS;
            }
            $this->info('A token signing key pair is in place already; --replace replaces it.');

            return self::SUCCESS;
        }
        $keys->make();
        $this->info('A token signing key pair is in place.');

        return self::SUCCESS;
    }
}
