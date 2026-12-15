<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Accounting\AccountingPostingState;
use App\Enums\Integrations\Capability;
use App\Enums\Tasks\TaskRecordType;
use App\Services\Integrations\PluginRegistry;
use App\Support\Accounting\AccountingPostingRow;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Tasks\AccountingPostingDetails;
use App\Support\Tasks\TaskDetails;
use Illuminate\Database\Query\Builder;

/**
 * The treasurer's task list of postings to mend (docs/design.md PAY-15, QBO-5, QUE-2, QUE-3): each posting of
 * an accounting plugin that is on which needs a person, whose object was deleted in the books, or which has
 * failed until its wait before the next try reached the longest, about the person the posting is of, since
 * its last refusal, with the type and id of the record it posts. Retry or Post again puts the posting back to wait, and it leaves the task list by itself;
 * nothing is stored to say it is in it.
 */
final readonly class AccountingPostingsTaskList implements TaskListReader
{
    /**
     * @param  AccountingPostings  $postings  The postings.
     * @param  PluginRegistry  $plugins  The accounting plugins that are on.
     */
    public function __construct(
        private AccountingPostings $postings,
        private PluginRegistry $plugins,
    ) {}

    /**
     * Every posting to mend, the oldest first.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->getDetails($this->toMend()->orderBy('id')->get()->all());
    }

    /**
     * How many postings are to mend.
     */
    #[\Override]
    public function count(): int
    {
        return $this->toMend()->count();
    }

    /**
     * One posting, while it is to mend.
     *
     * @param  PublicId  $recordId  The posting's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        return $this->getDetails($this->toMend()->where('public_id', $recordId->value)->get()->all())[0] ?? null;
    }

    /**
     * The try at which a failed posting's wait first reaches the longest: from then on it is a person's to look at.
     */
    public static function triesAtLongestWait(): int
    {
        $tries = 1;
        while (AccountingPostings::FIRST_WAIT_SECONDS * (2 ** ($tries - 1)) < AccountingPostings::LONGEST_WAIT_SECONDS) {
            $tries++;
        }

        return $tries;
    }

    /**
     * The query of the postings to mend, at the accounting plugins that are on.
     */
    private function toMend(): Builder
    {
        $plugins = [];
        foreach ($this->plugins->ofCapability(Capability::AccountingExporterInterface) as $plugin) {
            if ($plugin->recordId !== null) {
                $plugins[] = $plugin->recordId;
            }
        }

        return $this->postings->table()->whereIn('plugin_id', $plugins)
            ->where(static fn (Builder $query): Builder => $query->whereIn('state', [AccountingPostingState::NeedsPerson->value, AccountingPostingState::DeletedThere->value])
                ->orWhere(static fn (Builder $failed): Builder => $failed->where('state', AccountingPostingState::Failed->value)->where('tries', '>=', self::triesAtLongestWait())));
    }

    /**
     * The items of some postings.
     *
     * @param  array<array-key, mixed>  $rows  The postings' rows.
     * @return list<TaskDetails>
     */
    private function getDetails(array $rows): array
    {
        $postings = [];
        foreach ($rows as $row) {
            if ($row instanceof \stdClass) {
                $postings[] = AccountingPostingRow::of($row);
            }
        }
        $people = $this->postings->peopleOf($postings);
        $items = [];
        foreach ($postings as $posting) {
            $id = PublicId::fromText($posting->publicId);
            if ($id instanceof Refusal) {
                continue;
            }
            // A refusal is the posting's last change while it is to mend, so it is dated from when it last changed.
            $items[] = new TaskDetails(TaskRecordType::AccountingPosting, $id, $posting->personKey === null ? null : ($people[$posting->personKey] ?? null), $posting->updatedAt, accountingPosting: new AccountingPostingDetails($posting->recordType, $posting->recordId));
        }

        return $items;
    }
}
