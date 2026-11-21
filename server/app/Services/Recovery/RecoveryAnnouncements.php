<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use Illuminate\Database\Query\Builder;

/**
 * The moments of a case of a failed payment that were announced or asked, each once (docs/design.md PAY-9,
 * PAY-23, PAY-26, D154), a retry day the schedule asked among them: the working table `recovery_announcements`, one row for each moment of each case, and
 * its one writer and reader. A moment is claimed in the transaction that announces its hook, so a claim
 * rolled back announced nothing and the next run announces it.
 */
final readonly class RecoveryAnnouncements
{
    /** The day a person should get in touch came (PAY-26). */
    public const string NEEDS_CONTACT = 'needsContact';

    /** The case was recovered or ended (PAY-22). */
    public const string CLOSED = 'closed';

    /** The final notice before grace ends went (PAY-23, PAY-28). */
    public const string FINAL_NOTICE = 'finalNotice';

    /** The final notice went to the payer by text as well, or was sent so in the decent hours (PAY-23, NTF-7). */
    public const string FINAL_NOTICE_TEXT = 'finalNoticeText';

    /** The schedule asked for the retry of a day, which the day's number after the case opened follows (PAY-9). */
    public const string RETRY_ASKED = 'retryAsked:';

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes and reads the table.
     */
    public function __construct(private WorkingStore $store) {}

    /**
     * Claim a moment of a case, unless it was claimed before.
     *
     * @param  string  $caseId  The case's public id.
     * @param  string  $moment  One of the moments.
     * @param  \DateTimeInterface  $at  When.
     * @return bool Whether it was claimed now.
     */
    public function claim(string $caseId, string $moment, \DateTimeInterface $at): bool
    {
        return $this->store->statement(
            WorkingTable::RecoveryAnnouncements,
            'INSERT INTO recovery_announcements (subject_id, moment, announced_at) VALUES (?, ?, ?::timestamptz) ON CONFLICT (subject_id, moment) DO NOTHING',
            [$caseId, $moment, $at->format(self::MOMENT_FORMAT)],
        ) === 1;
    }

    /**
     * Whether a moment of a case was claimed.
     *
     * @param  string  $caseId  The case's public id.
     * @param  string  $moment  One of the moments.
     */
    public function was(string $caseId, string $moment): bool
    {
        return $this->store->table(WorkingTable::RecoveryAnnouncements)->where('subject_id', $caseId)->where('moment', $moment)->exists();
    }

    /**
     * A query of the public ids of the cases whose one moment was claimed, to leave them out of a read.
     *
     * @param  string  $moment  One of the moments.
     */
    public function casesAt(string $moment): Builder
    {
        return $this->store->table(WorkingTable::RecoveryAnnouncements)->where('moment', $moment)->select('subject_id');
    }
}
