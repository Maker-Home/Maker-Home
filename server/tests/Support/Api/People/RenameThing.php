<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginGuard;
use App\Services\Integrations\RollbackProofWrites;
use App\Services\Permissions\ProgramListsMemo;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Api\FailedResponse;
use App\Support\Api\ResponsePeople;
use App\Support\Api\ResponseWithheld;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PluginManifest;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Tests\Support\Audit\AuditedThing;

/**
 * Rename a thing of the audit tests, an operation that exists only in the tests, as {@see RunAgainScript}
 * says: the rename is one audit entry and one hook, and a try may ask a count, call a plugin, write what a
 * rollback keeps, hold the thing's row, mark the request, change the thing in place, and fail with a driver's
 * SQLSTATE. Each try notes what it found as it began.
 */
final readonly class RenameThing
{
    /**
     * @param  RunAgainScript  $script  What each try does, and what it found.
     * @param  ConnectionResolverInterface  $connections  The database.
     * @param  HookAnnouncer  $hooks  Announces the rename.
     * @param  AfterTransactions  $after  Where a count waits for the transaction to end.
     * @param  PluginGuard  $plugins  The boundary of a plugin call.
     * @param  RollbackProofWrites  $kept  Writes what a rollback keeps.
     * @param  ProgramListsMemo  $memo  A memo kept by the caller.
     * @param  PublicIdGenerator  $ids  Gives the plugin its id.
     * @param  Container  $container  Gives the call being answered.
     */
    public function __construct(
        private RunAgainScript $script,
        private ConnectionResolverInterface $connections,
        private HookAnnouncer $hooks,
        private AfterTransactions $after,
        private PluginGuard $plugins,
        private RollbackProofWrites $kept,
        private ProgramListsMemo $memo,
        private PublicIdGenerator $ids,
        private Container $container,
    ) {}

    /**
     * Rename it.
     *
     * @param  ChangeSampleRequest  $input  The new name.
     * @param  AuditedThing  $thingId  The thing.
     *
     * @throws \PDOException On a try the script fails.
     */
    public function __invoke(ChangeSampleRequest $input, AuditedThing $thingId): RunAgainResource|Refusal
    {
        $request = $this->container->make(Request::class);
        $run = ++$this->script->runs;
        $this->script->seen[] = [
            'withheld' => ResponseWithheld::of($request),
            'failed' => FailedResponse::isMarked($request),
            'people' => count(ResponsePeople::classesOf($request)),
            'name' => (string) $thingId->getAttribute('name'),
            'kept' => $this->memo->remember(Caller::of($request), static fn (): array => [$run]),
        ];
        $twin = $thingId->relationLoaded('twin') ? $thingId->getRelation('twin') : null;
        $this->script->found[] = [
            'original' => (string) $thingId->getRawOriginal('name'),
            'relations' => array_keys($thingId->getRelations()),
            'twin' => $twin instanceof AuditedThing ? (string) $twin->getAttribute('name') : null,
            'wasRecentlyCreated' => $thingId->wasRecentlyCreated,
        ];
        if ($run === 1 && $this->script->changesInPlace) {
            $thingId->setAttribute('name', 'changed-in-the-first-try');
            $thingId->syncOriginal();
            $thingId->wasRecentlyCreated = true;
            $thingId->setRelation('added', new AuditedThing);
            $twin?->setAttribute('name', 'changed-in-the-first-try');
        }
        $database = $this->connections->connection();
        if ($this->script->holdsRowFor !== null) {
            $database->statement("SET LOCAL lock_timeout = '{$this->script->holdsRowFor}ms'");
            (new AuditedThing)->newQuery()->whereKey($thingId->getKey())->lockForUpdate()->first();
        }
        if ($this->script->holdsSecond !== null) {
            ['row' => $second, 'mine' => $mine, 'partner' => $partner, 'nested' => $nested] = $this->script->holdsSecond;
            (new AuditedThing)->newQuery()->whereKey($thingId->getKey())->lockForUpdate()->first();
            // Say this try holds its first row, and wait until the partner holds its own; a try run again finds both free.
            $database->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$mine]);
            $database->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$partner]);
            $database->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$partner]);
            $holdSecond = static fn (): ?AuditedThing => (new AuditedThing)->newQuery()->whereKey($second)->lockForUpdate()->first();
            $nested ? $database->transaction($holdSecond) : $holdSecond();
        }
        if ($this->script->deletes) {
            $thingId->delete();
        } else {
            $thingId->setAttribute('name', $input->name());
            $thingId->save();
        }
        $this->hooks->announce(HookName::ReportExported, ['thingId' => (string) $thingId->getAttribute('public_id')]);
        if ($this->script->afterCommitFails) {
            $this->after->runOnceCommitted(static function (): void {
                $failure = new \PDOException('SQLSTATE[40P01]: the test\'s failure on purpose');
                $failure->errorInfo = ['40P01', 7, 'the test\'s failure on purpose'];

                throw $failure;
            });
        }
        if ($this->script->count) {
            $script = $this->script;
            $this->after->run(static function () use ($script): void {
                $script->counted++;
            });
        }
        if ($this->script->pluginAction !== null) {
            $this->plugins->call($this->plugin(), $this->script->pluginAction, static fn (): string => 'answered', static fn (mixed $answer): bool => $answer === 'answered');
        }
        if ($this->script->writeKept) {
            $script = $this->script;
            $this->kept->write(static function () use ($script): void {
                $script->keptWrites++;
            });
        }
        if ($run === 1 && $this->script->marksFirst) {
            ResponseWithheld::mark($request);
            FailedResponse::mark($request);
            ResponsePeople::keep($request, [(string) $thingId->getAttribute('public_id') => []]);
        }
        $failure = $this->script->failures[$run] ?? null;
        if ($failure !== null) {
            $this->fail($failure);
        }
        if ($this->script->refuses) {
            return new Refusal(RefusalCode::InChargeElsewhere, 'No.', 'Refused on purpose.');
        }

        return new RunAgainResource((string) $thingId->getAttribute('name'), $run);
    }

    /**
     * Throw a driver's failure with a SQLSTATE, out of the operation or inside a nested transaction.
     *
     * @param  string  $sqlState  The SQLSTATE.
     *
     * @throws \PDOException Always.
     */
    private function fail(string $sqlState): never
    {
        $failure = new \PDOException("SQLSTATE[{$sqlState}]: the test's failure on purpose");
        $failure->errorInfo = [$sqlState, 7, 'the test\'s failure on purpose'];
        if ($this->script->nested) {
            $this->connections->connection()->transaction(static function () use ($failure): never {
                throw $failure;
            });
        }

        throw $failure;
    }

    /**
     * A plugin of the tests' own, which no folder holds: the guard needs only its name.
     */
    private function plugin(): InstalledPlugin
    {
        return new InstalledPlugin(
            new PluginManifest('run-again-sample', '1.0.0', null, null, 'RunAgainSample\\Plugin', [], [], null, null, []),
            $this->ids->next(),
            PluginState::InUse,
            null,
            null,
        );
    }
}
