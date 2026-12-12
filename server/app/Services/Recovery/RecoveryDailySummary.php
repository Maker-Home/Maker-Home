<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Tasks\TaskListSummary;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryCaseLine;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\Tasks\TaskDetails;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The daily summary of the task list Payments to recover (docs/design.md PAY-27, QUE-4, SLK-6, SLK-9, P6):
 * for the organization's day before the post, how many cases of a failed payment opened, how many cases
 * need a personal contact now, and how many were recovered and the sum recovered on them. It is posted in
 * place of the task list's plain line, and not on a day all three are nothing.
 *
 * Each number is worked out when it is asked for, and nothing is stored for it. A case opened on the day
 * it was opened on. A case needs a personal contact now while it is a task of the list
 * ({@see PaymentsToRecover}), the one answer to that. A case was recovered on a day when it is recovered
 * now ({@see RecoveryReader::standingFrom()}) and the last write to its lines, a payment's share or an
 * amount waived or voided, fell on that day; its sum is what payments and credits paid of its lines since
 * it opened. The post names nobody: three numbers and a sum.
 */
final readonly class RecoveryDailySummary implements TaskListSummary
{
    /** The key of the summary in the catalogue of notifications. */
    public const string NOTIFICATION_KEY = 'recovery.dailySummary';

    /** The table of the payments' and credits' shares of lines. */
    private const string ALLOCATIONS = 'payment_allocations';

    /** The table of the amounts of lines waived or voided. */
    private const string ADJUSTMENTS = 'invoice_adjustments';

    /** How many cases are read at once. */
    private const int BATCH = 200;

    /** The made-up link a preview and a test send show. */
    private const string SAMPLE_LINK = 'https://members.example.org/admin/taskLists/paymentsToRecover';

    /**
     * @param  RecoveryReader  $reader  Where each case stands.
     * @param  PaymentsToRecover  $taskList  The cases that need a personal contact now.
     * @param  MembershipDays  $days  Where a day ends, in the organization's time zone.
     * @param  LedgerReader  $ledger  The currency the sum is in.
     */
    public function __construct(
        private RecoveryReader $reader,
        private PaymentsToRecover $taskList,
        private MembershipDays $days,
        private LedgerReader $ledger,
    ) {}

    /**
     * The summary as the catalogue of notifications holds it: a post to a shared place, sent by the daily
     * summary of the task lists and caused by no hook.
     */
    public static function notification(): NotificationEntry
    {
        return new NotificationEntry(
            key: self::NOTIFICATION_KEY,
            hook: null,
            receivers: null,
            audience: Audience::Channel,
            channels: [Channel::ChatChannel],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::DailySummary,
            defaults: [Wording::short('Payments to recover, yesterday: {opened} new, {recovered} recovered ({recoveredSum}). Need a personal contact now: {needsContact}. {link}')],
            samples: ['opened' => '2', 'recovered' => '1', 'recoveredSum' => '$25.00', 'needsContact' => '3', 'link' => self::SAMPLE_LINK],
            handedAgainOnSchedule: true,
        );
    }

    /**
     * The key of its notice.
     */
    #[\Override]
    public function notificationKey(): string
    {
        return self::NOTIFICATION_KEY;
    }

    /**
     * The numbers of the day before the post's; null when all three are nothing.
     *
     * @param  string  $date  The day of the post, `Y-m-d` in the organization's time zone.
     * @return ?array<string, string>
     */
    #[\Override]
    public function getValues(string $date): ?array
    {
        $before = MembershipDetails::addDays($date, -1);
        $opened = RecoveryCase::query()->where('opened_on', $before)->count();
        $needsContact = count(array_filter($this->taskList->list(), static fn (TaskDetails $detail): bool => $detail->type === TaskRecordType::RecoveryCase));
        [$recovered, $sum] = $this->recoveredOn($before);
        if ($opened === 0 && $needsContact === 0 && $recovered === 0) {
            return null;
        }

        return [
            'opened' => (string) $opened,
            'recovered' => (string) $recovered,
            'recoveredSum' => LedgerAmounts::words(new Money($sum, $this->ledger->currency())),
            'needsContact' => (string) $needsContact,
        ];
    }

    /**
     * How many cases were recovered on a day, and the sum recovered on them: each case written to on the
     * day that is recovered now and whose lines were last written to that day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return array{int, int} The count, and the sum in minor units.
     */
    private function recoveredOn(string $day): array
    {
        $after = $this->days->momentOf(MembershipDetails::addDays($day, -1));
        $until = $this->days->momentOf($day);
        $written = static fn (QueryBuilder $query, string $table): QueryBuilder => $query->from($table)->select('invoice_line_id')
            ->where('created_at', '>', $after)->where('created_at', '<=', $until);
        $caseKeys = RecoveryCaseLine::query()
            ->where(static fn (Builder $query): Builder => $query->whereIn('invoice_line_id', static fn (QueryBuilder $lines): QueryBuilder => $written($lines, self::ALLOCATIONS))
                ->orWhereIn('invoice_line_id', static fn (QueryBuilder $lines): QueryBuilder => $written($lines, self::ADJUSTMENTS)))
            ->distinct()->orderBy('recovery_case_id')->pluck('recovery_case_id')->map(static fn (mixed $key): int => (int) $key)->all();
        $count = 0;
        $sum = 0;
        foreach (array_chunk($caseKeys, self::BATCH) as $keys) {
            $cases = array_values(RecoveryCase::query()->whereIn('id', $keys)->orderBy('id')->get()->all());
            $recovered = [];
            foreach ($this->reader->getDetails($cases) as $key => $details) {
                if ($this->reader->standingFrom($details) === RecoveryCaseStanding::Recovered) {
                    $recovered[] = $key;
                }
            }
            if ($recovered === []) {
                continue;
            }
            $lastWrites = $this->lastWrites($recovered);
            $onTheDay = array_values(array_filter($recovered, static fn (int $key): bool => isset($lastWrites[$key]) && $lastWrites[$key] > $after && $lastWrites[$key] <= $until));
            $count += count($onTheDay);
            $sum += $onTheDay === [] ? 0 : array_sum($this->paidSinceOpened($onTheDay));
        }

        return [$count, $sum];
    }

    /**
     * The last write to the lines of each of some cases: a payment's share, or an amount waived or voided.
     *
     * @param  list<int>  $caseKeys  The cases' row keys.
     * @return array<int, \DateTimeImmutable> By each case's row key, for each case whose lines were written to.
     */
    private function lastWrites(array $caseKeys): array
    {
        $last = [];
        foreach ([self::ALLOCATIONS, self::ADJUSTMENTS] as $table) {
            $rows = RecoveryCaseLine::query()->toBase()
                ->join($table, $table.'.invoice_line_id', '=', 'recovery_case_lines.invoice_line_id')
                ->whereIn('recovery_case_lines.recovery_case_id', $caseKeys)
                ->groupBy('recovery_case_lines.recovery_case_id')
                ->selectRaw('recovery_case_lines.recovery_case_id as case_key, max('.$table.'.created_at) as written_at')
                ->get();
            foreach ($rows as $row) {
                $moment = new \DateTimeImmutable((string) $row->written_at);
                $key = (int) $row->case_key;
                if (! isset($last[$key]) || $moment > $last[$key]) {
                    $last[$key] = $moment;
                }
            }
        }

        return $last;
    }

    /**
     * What payments and credits paid of the lines of each of some cases since it opened, in minor units.
     *
     * @param  list<int>  $caseKeys  The cases' row keys.
     * @return array<int, int> By each case's row key.
     */
    private function paidSinceOpened(array $caseKeys): array
    {
        $allocations = self::ALLOCATIONS;
        $rows = RecoveryCaseLine::query()->toBase()
            ->join($allocations, $allocations.'.invoice_line_id', '=', 'recovery_case_lines.invoice_line_id')
            ->join('recovery_cases', 'recovery_cases.id', '=', 'recovery_case_lines.recovery_case_id')
            ->whereIn('recovery_case_lines.recovery_case_id', $caseKeys)
            ->whereColumn($allocations.'.created_at', '>=', 'recovery_cases.opened_at')
            ->groupBy('recovery_case_lines.recovery_case_id')
            ->selectRaw('recovery_case_lines.recovery_case_id as case_key, sum('.$allocations.'.amount) as paid')
            ->get();
        $paid = [];
        foreach ($rows as $row) {
            $paid[(int) $row->case_key] = (int) $row->paid;
        }

        return $paid;
    }
}
