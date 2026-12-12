<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Contracts\Capabilities\AccountingParty;
use App\Contracts\Capabilities\AccountingRecord;
use App\Contracts\Capabilities\AccountingScope;
use App\Contracts\Capabilities\AccountingVoided;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Accounting\AccountingPostingState;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Services\Integrations\GuardedAccountingExporterPlugin;
use App\Services\Integrations\PluginConnections;
use App\Services\Integrations\PluginRegistry;
use App\Support\Accounting\AccountingPostingRow;
use App\Support\Accounting\AccountingSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * The accounting export (docs/design.md PAY-15, QBO-5, QBO-10): posts each record of money to the accounting
 * plugin the money setting names, from the first day it names, once recorded, and retries.
 *
 * A run finds what waits ({@see AccountingRecords::waiting()}), makes each a posting, and posts the postings
 * that wait and the failed ones whose time has come, one at a time, under the run's lock and the plugin's
 * connection lock. A refusal for something a person must mend waits for Retry; one for an object deleted in the
 * books waits for Post again, which first asks the books whether it is still there. A failure never blocks
 * the money act that recorded the record: posting is the job's alone.
 */
final readonly class AccountingExport
{
    /** The lock one run holds, so two runs never post the same record at once. */
    public const string RUN_LOCK = 'accounting.export.run';

    /** The most records one run finds and posts. */
    public const int RUN_LIMIT = 200;

    /**
     * @param  PluginRegistry  $registry  The accounting plugins.
     * @param  SettingsReader  $settings  Which plugin, and from when.
     * @param  AccountingRecords  $records  What waits, and each record.
     * @param  AccountingPostings  $postings  The postings.
     * @param  PluginConnections  $connections  The plugin's connection lock.
     * @param  NamedLock  $locks  The run's lock.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private PluginRegistry $registry,
        private SettingsReader $settings,
        private AccountingRecords $records,
        private AccountingPostings $postings,
        private PluginConnections $connections,
        private NamedLock $locks,
        private LoggerInterface $log,
    ) {}

    /**
     * The accounting plugin the setting names, on and handed out; null where it names none.
     *
     * @return array{0: InstalledPlugin, 1: GuardedAccountingExporterPlugin}|Refusal|null A refusal with code `unavailable` where the one named is off or cannot be made.
     */
    public function chosen(): array|Refusal|null
    {
        $named = trim($this->settings->text(AccountingSettings::PLUGIN));
        if ($named === '') {
            return null;
        }
        foreach ($this->registry->ofCapability(Capability::AccountingExporterInterface) as $plugin) {
            if ($plugin->id->value === $named && $plugin->recordId !== null) {
                $handed = $this->registry->accountingExporter($plugin);

                return $handed instanceof Refusal ? $handed : [$plugin, $handed];
            }
        }

        return new Refusal(RefusalCode::Unavailable, 'The accounting plugin the money settings name is not installed or is off.', 'The setting '.AccountingSettings::PLUGIN.' names a plugin that is not handed out.');
    }

    /**
     * What is wrong with a value of the setting that names the plugin: empty, or the id of an accounting plugin
     * that is on.
     *
     * @param  string  $value  The value.
     * @return ?string Null when it may be stored.
     */
    public function settingProblem(string $value): ?string
    {
        $named = trim($value);
        if ($named === '') {
            return null;
        }
        foreach ($this->registry->ofCapability(Capability::AccountingExporterInterface) as $plugin) {
            if ($plugin->id->value === $named) {
                return null;
            }
        }

        return 'No accounting plugin with this id is on; turn it on first, then name it.';
    }

    /**
     * Whose sales the chosen plugin posts; none where no plugin is chosen.
     */
    public function scope(): AccountingScope
    {
        $chosen = $this->chosen();

        $scope = is_array($chosen) ? $this->connections->underLock($chosen[0], static fn (): AccountingScope => $chosen[1]->scope()) : null;

        return $scope instanceof AccountingScope ? $scope : new AccountingScope;
    }

    /**
     * Whose sales the chosen plugin posts and the company it posts to, or why that cannot be told now.
     *
     * @return AccountingScope|Refusal A refusal with code `unavailable` where no plugin is chosen, it is off, its lock is held past
     *                                 the wait, or it is connected to no company.
     */
    public function scopeOrRefusal(): AccountingScope|Refusal
    {
        $chosen = $this->chosen();
        if (! is_array($chosen)) {
            return $chosen ?? new Refusal(RefusalCode::Unavailable, 'No accounting plugin is named in the money settings.', 'The setting accountingExportPlugin is empty.');
        }
        $exporter = $chosen[1];
        $scope = $this->connections->underLock($chosen[0], static fn (): AccountingScope => $exporter->scope());
        if ($scope instanceof AccountingScope && $scope->company === '') {
            return new Refusal(RefusalCode::Unavailable, 'The accounting plugin is connected to no company yet. Connect it first.', 'The scope names no company.');
        }

        return $scope;
    }

    /**
     * Find what waits and post it, with the failed postings whose time has come: one run.
     *
     * @return ?int How many were posted; null where no plugin is chosen, no first day is set, or another run is at work.
     */
    public function run(): ?int
    {
        $from = trim($this->settings->text(AccountingSettings::FROM));
        $chosen = $this->chosen();
        if ($from === '' || $chosen === null) {
            return null;
        }
        if ($chosen instanceof Refusal) {
            $this->log->warning('The accounting export cannot post: its plugin is not handed out', ['words' => $chosen->message]);

            return null;
        }
        if ($this->connections->connected($chosen[0]) === false) {
            // Nothing is tried while the plugin is not connected: what waits is posted once it is, and no posting
            // is marked for a person meanwhile.
            return null;
        }
        if (! $this->locks->acquireForSession(self::RUN_LOCK, 0)) {
            return null;
        }
        try {
            [$plugin, $exporter] = $chosen;
            $pluginKey = (int) $plugin->recordId;
            $scope = $this->connections->underLock($plugin, static fn (): AccountingScope => $exporter->scope());
            if ($scope instanceof Refusal) {
                return null;
            }
            foreach ($this->records->waiting($pluginKey, $scope, $from, $this->settings->boolean(AccountingSettings::OUTSIDE_SALES), self::RUN_LIMIT) as $waiting) {
                $details = $this->records->getDetails($waiting['type'], $waiting['id'], $waiting['day']);
                if ($details !== null) {
                    $this->postings->ensure($pluginKey, $waiting['type'], $waiting['id'], $waiting['day'], $details['currency'], $details['amount'], $details['person'], $details['paymentPlugin']);
                }
            }
            $posted = 0;
            $this->postings->followSwitches($pluginKey, array_keys($scope->postsSalesFrom));
            foreach ($this->postings->due($pluginKey, self::RUN_LIMIT) as $posting) {
                if ($this->post($plugin, $exporter, $posting, $scope) === AccountingPostingState::Posted) {
                    $posted++;
                }
            }

            return $posted;
        } finally {
            $this->locks->releaseForSession(self::RUN_LOCK);
        }
    }

    /**
     * Try one posting now.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  GuardedAccountingExporterPlugin  $exporter  The plugin, handed out.
     * @param  AccountingPostingRow  $posting  The posting.
     * @param  AccountingScope  $scope  Whose sales the plugin posts, and the company it posts to.
     * @return AccountingPostingState Where it stands after.
     */
    public function post(InstalledPlugin $plugin, GuardedAccountingExporterPlugin $exporter, AccountingPostingRow $posting, AccountingScope $scope): AccountingPostingState
    {
        $record = $this->records->build($posting, (int) $plugin->recordId);
        if ($record instanceof AccountingRecord && $record->party !== null) {
            // The ids the books gave the person are those of the company the plugin posts to now, and no other's.
            $person = $this->postings->personKeyOf($record->party->personId);
            $references = [];
            foreach ($person === null ? [] : $this->postings->payeesOf((int) $plugin->recordId, $scope->company, $person) as $type => $payee) {
                $references[$type] = $payee['reference'];
            }
            $record = $record->withParty(new AccountingParty($record->party->personId, $record->party->name, $record->party->email, $references));
        }
        if ($record === null) {
            $this->postings->refused($posting, AccountingPostingState::NeedsPerson, RefusalCode::NotFound->value, 'The record is no longer on file.');

            return AccountingPostingState::NeedsPerson;
        }
        $attempt = $record instanceof Refusal ? $record : $record->withRequestId($posting->requestId);
        $result = $attempt instanceof Refusal ? $attempt : $this->connections->underLock($plugin, static fn (): mixed => $exporter->post($attempt));
        if (! $result instanceof Refusal) {
            $this->postings->posted($posting, $result, $scope->company);
            $this->log->info('A record was posted to the books', ['posting' => $posting->publicId, 'type' => $posting->recordType->value]);

            return AccountingPostingState::Posted;
        }
        $state = match ($result->code) {
            RefusalCode::NeedsPerson => AccountingPostingState::NeedsPerson,
            RefusalCode::GoneThere => AccountingPostingState::DeletedThere,
            default => AccountingPostingState::Failed,
        };
        $this->postings->refused($posting, $state, $result->code->value, $result->message);
        $this->log->info('A record was not posted to the books', ['posting' => $posting->publicId, 'type' => $posting->recordType->value, 'code' => $result->code->value]);

        return $state;
    }

    /**
     * Retry a posting that failed or needs a person, now (W-150).
     *
     * @param  AccountingPostingRow  $posting  The posting.
     * @return AccountingPostingRow|Refusal The posting as it now stands; a refusal with code `postingStateRefused`
     *                                      for one in another state, `unavailable` where its plugin is not handed out.
     */
    public function retry(AccountingPostingRow $posting): AccountingPostingRow|Refusal
    {
        if ($posting->state !== AccountingPostingState::Failed && $posting->state !== AccountingPostingState::NeedsPerson && $posting->state !== AccountingPostingState::Waiting) {
            return new Refusal(RefusalCode::PostingStateRefused, 'Only a posting that failed or waits for a person is retried.', 'Retry takes a posting that is waiting, failed or needs a person.');
        }

        return $this->tryNow($posting);
    }

    /**
     * Post again a posting whose object was deleted in the books (QBO-5): only once a read shows it gone.
     *
     * @param  AccountingPostingRow  $posting  The posting.
     * @return AccountingPostingRow|Refusal The posting as it now stands; a refusal with code `postingStateRefused`
     *                                      for one in another state, `alreadyExists` while the object is in the books.
     */
    public function repost(AccountingPostingRow $posting): AccountingPostingRow|Refusal
    {
        if ($posting->state !== AccountingPostingState::DeletedThere && $posting->state !== AccountingPostingState::Posted) {
            return new Refusal(RefusalCode::PostingStateRefused, 'Only a posting whose object was deleted in the books is posted again.', 'Post again takes a posting deleted there, or posted.');
        }
        $handed = $this->handedFor($posting);
        if ($handed instanceof Refusal) {
            return $handed;
        }
        [$plugin, $exporter] = $handed;
        if ($posting->externalType !== null && $posting->externalId !== null) {
            $object = new AccountingVoided($posting->externalType, $posting->externalId);
            $there = $this->connections->underLock($plugin, static fn (): bool|Refusal => $exporter->exists($object));
            if ($there instanceof Refusal) {
                return $there;
            }
            if ($there) {
                return new Refusal(RefusalCode::AlreadyExists, 'It is still in the books, so it is not posted again. Delete it there first, or leave it.', 'The books still hold the object the posting made (QBO-5).');
            }
        }

        return $this->tryNow($posting, true);
    }

    /**
     * Put a posting back to wait and try it at once.
     *
     * @param  AccountingPostingRow  $posting  The posting.
     * @param  bool  $newAttempt  Whether it is a new attempt with a request id of its own, as Post again is.
     * @return AccountingPostingRow|Refusal As it now stands.
     */
    private function tryNow(AccountingPostingRow $posting, bool $newAttempt = false): AccountingPostingRow|Refusal
    {
        $handed = $this->handedFor($posting);
        if ($handed instanceof Refusal) {
            return $handed;
        }
        $this->postings->again($posting, $newAttempt);
        $again = $this->postings->find($posting->publicId);
        if ($again === null) {
            return new Refusal(RefusalCode::NotFound, 'The posting is gone.', 'The posting was not found again.');
        }
        $exporter = $handed[1];
        $scope = $this->connections->underLock($handed[0], static fn (): AccountingScope => $exporter->scope());
        $this->post($handed[0], $exporter, $again, $scope instanceof AccountingScope ? $scope : new AccountingScope);

        return $this->postings->find($posting->publicId) ?? $again;
    }

    /**
     * The plugin a posting was made at, handed out.
     *
     * @param  AccountingPostingRow  $posting  The posting.
     * @return array{0: InstalledPlugin, 1: GuardedAccountingExporterPlugin}|Refusal A refusal with code `unavailable` where it is off.
     */
    private function handedFor(AccountingPostingRow $posting): array|Refusal
    {
        foreach ($this->registry->ofCapability(Capability::AccountingExporterInterface) as $plugin) {
            if ($plugin->recordId === $posting->pluginKey) {
                $handed = $this->registry->accountingExporter($plugin);

                return $handed instanceof Refusal ? $handed : [$plugin, $handed];
            }
        }

        return new Refusal(RefusalCode::Unavailable, 'The accounting plugin this was posted to is off.', 'The posting\'s plugin is not handed out.');
    }
}
