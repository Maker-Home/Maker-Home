<?php

declare(strict_types=1);

namespace App\Console\Commands\Admin;

use App\Contracts\ActorContext;
use App\Contracts\People\PersonRecords;
use App\Contracts\SignIn\SignInSessions;
use App\Services\Audit\CommandLineActors;
use App\Services\Badges\BadgeEnrollments;
use App\Services\SignInPages\SignInLinks;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Signs everyone out (docs/design.md SEC-29, D160, D177, API-18): the one-step response after a breach,
 * run on the server, and reachable from nowhere else. It ends every sign-in session and every personal
 * token, and with them every token, renewal value and code issued under them, and uses up every link
 * of the sign-in pages not yet used (R94), and revokes every phone enrolled for a badge, as ending every
 * sign-in session of a person does (ACC-28, R30). The links are used up first and the sessions ended second,
 * so a link pressed while the command runs finds itself used and starts no session that outlives it; a
 * link asked for afterwards works. It ends no integration key: keys are revoked one by one.
 *
 * It always finishes. A row is ended at its own moment where the clock was set back past it, and a row the
 * database still refuses stops nothing else: the command names each by its table and row key, and exits
 * with a failure. Running it again ends what is left.
 *
 * The writes name the person they are made for with `--for`, as every write from the command line does,
 * and the trail records each as the command line's, for that person. On a terminal it asks first.
 *
 *     mh admin sign-everyone-out --for=<person id>
 */
#[Signature('mh:admin:sign-everyone-out
    {--for= : The id of the person the change is made for}')]
#[Description('Sign everyone out and end every personal access token. Run on the server after a breach')]
final class SignEveryoneOutCommand extends Command
{
    /**
     * End every session.
     *
     * @param  SignInSessions  $sessions  Ends them.
     * @param  PersonRecords  $people  Finds the person `--for` names.
     * @param  ActorContext  $actors  Sets the command line as acting.
     * @param  CommandLineActors  $commandLine  Makes that actor.
     * @param  SignInLinks  $links  Uses up every unused link.
     * @param  BadgeEnrollments  $enrollments  Revokes every phone.
     */
    public function handle(SignInSessions $sessions, PersonRecords $people, ActorContext $actors, CommandLineActors $commandLine, SignInLinks $links, BadgeEnrollments $enrollments): int
    {
        $forOption = $this->option('for');
        $for = is_string($forOption) && $forOption !== '' ? PublicId::fromText($forOption) : null;
        if ($for === null) {
            $this->error('A write names the person it is made for: give --for=<person id>. Nothing was done.');

            return self::FAILURE;
        }
        if ($for instanceof Refusal || $people->find($for->value) === null) {
            $this->error('No person was found with the id --for names. Nothing was done.');

            return self::FAILURE;
        }
        if ($this->input->isInteractive() && ! $this->confirm('Sign everyone out and end every personal access token now?', false)) {
            $this->line('Nothing was done.');

            return self::FAILURE;
        }
        [$usedUp, $ended, $revoked] = $actors->actingAs($commandLine->forPerson($for), static fn (): array => [$links->useUpEveryones(), $sessions->endEveryone(), $enrollments->revokeEveryone()]);
        $refused = [...$usedUp->refused, ...$ended->refused, ...$revoked->refused];
        if ($refused === []) {
            $this->info("Everyone is signed out: {$ended->ended} sign-in sessions and personal tokens ended, {$usedUp->ended} unused links stopped working, and {$revoked->ended} phones' badges revoked. No integration key was changed.");

            return self::SUCCESS;
        }
        $this->line("{$ended->ended} sign-in sessions and personal tokens ended, {$usedUp->ended} unused links stopped working, and {$revoked->ended} phones' badges revoked. No integration key was changed.");
        $this->error('Not everyone is signed out: '.count($refused).' rows could not be ended. Run the command again to end what is left. The rows:');
        foreach ($refused as $row) {
            $this->error("{$row['table']} {$row['id']}");
        }

        return self::FAILURE;
    }
}
