<?php

declare(strict_types=1);

namespace App\Console\Commands\Admin;

use App\Contracts\ActorContext;
use App\Contracts\People\PersonRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Services\Audit\CommandLineActors;
use App\Services\Badges\BadgeEnrollments;
use App\Services\SignInPages\SignInLinks;
use App\Support\Database\BulkEnd;
use App\Support\Database\BulkEndResult;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Psr\Log\LoggerInterface;

/**
 * Signs everyone out (docs/design.md SEC-29, D160, D177, API-18): the one-step response after a breach,
 * run on the server, and reachable from nowhere else. It ends every sign-in session and every personal
 * token, and with them every token, renewal value and code issued under them, and uses up every link
 * of the sign-in pages not yet used (R94), and revokes every phone enrolled for a badge, as ending every
 * sign-in session of a person does (ACC-28, R30). It ends no integration key: keys are revoked one by one.
 *
 * The order puts what cuts off the most first. The sessions are ended first, with every token, renewal
 * value and code issued under them, so the people signed in now are signed out at once, however many
 * unused links a site has kept. Every token, renewal value and code left is revoked second, in one
 * statement each. The links are used up third and the phones revoked last. A session started from a link
 * pressed before its link was used up is ended by the next pass. A link asked for afterwards works.
 *
 * It always finishes. A row is ended at its own moment where the clock was set back past it. The four
 * parts run as passes, and the passes are repeated until one ends nothing and refuses nothing new, so
 * anything made while an earlier pass ran (a session started by a request already under way, a personal
 * token, a link, a phone) is ended by a later one. Whatever one row or one chunk throws stops nothing
 * else, a part that throws stops none of the others, and a row refused once is not tried again in the
 * same run. The passes have a most: where every one of them still ends something, as when a browser is
 * given new tokens in each, the command stops after the last and names each part still finding new rows.
 * The command names each row not ended by its table and row key, and each part that stopped by its table,
 * and then exits with a failure. Running it again ends what is left. A request already under way when its
 * session is ended can still make something after the last pass, so a run that finishes says to run it
 * again if people were using the site while it ran.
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
    /** The part that revokes every token, renewal value and code. */
    private const string TOKENS = 'tokens';

    /** The table a stopped token part is named by. */
    private const string TOKENS_TABLE = 'oauth_access_tokens';

    /** The part that uses up the links, named by its table. */
    private const string LINKS = 'sign_in_links';

    /** The part that ends the sessions, named by its table. */
    private const string SESSIONS = 'sign_in_sessions';

    /** The part that revokes the phones, named by its table. */
    private const string PHONES = 'badge_enrollments';

    /** The most passes a run makes; where the last still ends something, the run stops with a failure. */
    private const int MOST_PASSES = 5;

    /**
     * End every session.
     *
     * @param  SignInSessionRepository  $sessions  Ends them.
     * @param  PersonRepository  $people  Finds the person `--for` names.
     * @param  ActorContext  $actors  Sets the command line as acting.
     * @param  CommandLineActors  $commandLine  Makes that actor.
     * @param  SignInLinks  $links  Uses up every unused link.
     * @param  BadgeEnrollments  $enrollments  Revokes every phone.
     * @param  LoggerInterface  $log  Says how the run went, and what stopped.
     */
    public function handle(SignInSessionRepository $sessions, PersonRepository $people, ActorContext $actors, CommandLineActors $commandLine, SignInLinks $links, BadgeEnrollments $enrollments, LoggerInterface $log): int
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
        $done = ['tokens' => 0, self::LINKS => 0, self::SESSIONS => 0, self::PHONES => 0, 'refused' => [], 'stopped' => [], 'still' => [], 'passes' => 0];
        try {
            $actors->actingAs($commandLine->forPerson($for), function () use (&$done, $sessions, $links, $enrollments, $log): void {
                $this->signOutEveryone($done, $sessions, $links, $enrollments, $log);
            });
        } catch (\Throwable $failure) {
            $done['stopped'] = array_values(array_unique([...$done['stopped'], self::TOKENS_TABLE, self::LINKS, self::SESSIONS, self::PHONES]));
            $log->error('Signing everyone out stopped', ['failure' => BulkEnd::described($failure)]);
        }
        $log->info('Signing everyone out ran', ['passes' => $done['passes'], 'refused' => count($done['refused']), 'stopped' => $done['stopped'], 'still' => $done['still']]);
        $counts = "{$done[self::SESSIONS]} sign-in sessions and personal tokens ended, {$done[self::TOKENS]} other tokens and codes revoked, {$done[self::LINKS]} unused links stopped working, and {$done[self::PHONES]} phones' badges revoked. No integration key was changed.";
        if ($done['refused'] === [] && $done['stopped'] === [] && $done['still'] === []) {
            $this->info("Everyone is signed out: {$counts}");
            $this->line('Run the command again if people were using the site while it ran.');

            return self::SUCCESS;
        }
        $this->line($counts);
        if ($done['still'] !== []) {
            $this->error('The command stopped after '.self::MOST_PASSES.' passes, since each still found something new to end.');
        }
        $this->error('Not everyone is signed out: '.count($done['refused']).' rows could not be ended and '.(count($done['stopped']) + count($done['still'])).' parts did not finish. Run the command again to end what is left. Not ended:');
        foreach ($done['stopped'] as $table) {
            $this->error("{$table} (not finished)");
        }
        foreach ($done['still'] as $table) {
            $this->error("{$table} (still finding new rows)");
        }
        foreach ($done['refused'] as $row) {
            $this->error("{$row['table']} {$row['id']}");
        }

        return self::FAILURE;
    }

    /**
     * The passes: each of the four parts in a try of its own, the sessions first, repeated until a pass
     * ends nothing and refuses nothing new, or until the most passes are made. A row refused is kept in the
     * list and skipped by every later pass, and a part that throws counts as nothing new, so a row or a
     * part that fails every time cannot keep it going. Where the last pass still ended something, the
     * parts that did are kept as still finding new rows.
     *
     * @param  array{tokens: int, sign_in_links: int, sign_in_sessions: int, badge_enrollments: int, refused: list<array{table: string, id: int}>, stopped: list<string>, still: list<string>, passes: int}  $done  What was done, added to as it goes.
     * @param  SignInSessionRepository  $sessions  Revokes the tokens and ends the sessions.
     * @param  SignInLinks  $links  Uses up the links.
     * @param  BadgeEnrollments  $enrollments  Revokes the phones.
     * @param  LoggerInterface  $log  Where a part that stopped is logged.
     */
    private function signOutEveryone(array &$done, SignInSessionRepository $sessions, SignInLinks $links, BadgeEnrollments $enrollments, LoggerInterface $log): void
    {
        do {
            $done['passes']++;
            $new = 0;
            $finding = [];
            foreach ([self::SESSIONS, self::TOKENS, self::LINKS, self::PHONES] as $part) {
                try {
                    $result = match ($part) {
                        self::TOKENS => new BulkEndResult($sessions->revokeAllTokens()),
                        self::LINKS => $links->useUpEveryones($done['refused']),
                        self::SESSIONS => $sessions->endAllSessions($done['refused']),
                        self::PHONES => $enrollments->revokeEveryone($done['refused']),
                    };
                } catch (\Throwable $failure) {
                    $table = $part === self::TOKENS ? self::TOKENS_TABLE : $part;
                    if (! in_array($table, $done['stopped'], true)) {
                        $done['stopped'][] = $table;
                    }
                    $log->error('A part of signing everyone out stopped', ['table' => $table, 'failure' => BulkEnd::described($failure)]);

                    continue;
                }
                $done[$part] += $result->ended;
                $done['refused'] = [...$done['refused'], ...$result->refused];
                $found = $result->ended + count($result->refused);
                if ($found > 0) {
                    $finding[] = $part === self::TOKENS ? self::TOKENS_TABLE : $part;
                }
                $new += $found;
            }
        } while ($new > 0 && $done['passes'] < self::MOST_PASSES);
        if ($new > 0) {
            $done['still'] = $finding;
        }
    }
}
