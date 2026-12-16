<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Services\System\PublicIdRewrite;
use App\Support\PublicId;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * Gives every public id that is not {@see PublicId::LENGTH} characters a new one, once, and writes the new id
 * wherever a record is named by the old one, the audit trail's chain made again ({@see PublicIdRewrite}).
 * Nothing resolves an old id afterwards.
 *
 * A dry run says how many ids of each table would change. A write run does it all in one transaction as a
 * migration's work, writes no audit entry and so acts for nobody: it takes no `--for`. It then says how many
 * rows of each table were given a new id, how many rows of each column that names a record were written
 * again, how many entries of the trail were given a new fingerprint, and each registered client's new id,
 * which the frontend that signs in as that client is given in its `MH_CLIENT_ID` before it signs anyone in
 * again. The search engine's copy is brought in step by its hourly catch-up, or at once by
 * `mh search catch-up`. Where every id is already of the length there is nothing to do, and it says so.
 *
 *     mh oneoff rewrite-public-ids                 What would change
 *     mh oneoff rewrite-public-ids --dry-run=no    Change it
 */
#[Signature('mh:oneoff:rewrite-public-ids')]
#[Description('Give every public id not of the length a new one, once')]
final class RewritePublicIdsCommand extends OneOffCommand
{
    /**
     * @param  PublicIdRewrite  $rewrite  Does the work.
     */
    public function __construct(private readonly PublicIdRewrite $rewrite)
    {
        parent::__construct();
    }

    /**
     * It writes no record through the audit path.
     */
    #[\Override]
    protected function actsForNobody(): bool
    {
        return true;
    }

    /**
     * Survey, then write on a write run.
     *
     * @param  OneOffRun  $run  Whether this is a dry run.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $survey = $this->rewrite->survey();
        if ($survey === []) {
            $this->line('Every public id is already '.PublicId::LENGTH.' characters: nothing to do.');

            return self::SUCCESS;
        }
        $rows = [];
        foreach ($survey as $table => $count) {
            $rows[] = [$table, (string) $count];
        }
        if (! $this->confirmChanges($run, ['Table', 'Ids to give new ones'], $rows)) {
            return self::SUCCESS;
        }
        try {
            $report = $this->rewrite->run();
        } catch (\RuntimeException $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        }
        $this->table(['Table', 'Rows given a new id'], array_map(static fn (string $table, int $count): array => [$table, (string) $count], array_keys($report->given), $report->given));
        $this->table(['Column that names a record', 'Rows written again'], array_map(static fn (string $column, int $count): array => [$column, (string) $count], array_keys($report->named), $report->named));
        $this->line("Entries of the audit trail given a new fingerprint: {$report->rechained}.");
        foreach ($report->clients as $client) {
            $this->line("The client {$client['name']} is now {$client['new']} (it was {$client['old']}): give the frontend that signs in as it MH_CLIENT_ID={$client['new']}.");
        }
        $this->line('The search engine\'s copy is brought in step by its hourly catch-up; mh search catch-up does it now.');

        return self::SUCCESS;
    }
}
