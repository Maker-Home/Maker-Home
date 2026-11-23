<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Enums\Access\ToolSessionEndReason;
use App\Enums\Access\ToolSessionMode;
use App\Models\Access\AccessRecord;
use App\Models\Access\ToolSession;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Services\Access\ToolSessions;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Access\AccessQuestion;
use App\Support\Areas\AreaChain;
use Database\Fixtures\AccessBenchFixture;

/**
 * The sessions at the sample tools over the past {@see DAYS_BACK} days (docs/design.md ACC-9): for each
 * sample person the one decider lets into a sample tool now, a few sessions at the sample tools it lets
 * them into, as the bench reader's key asked, each with the allowed record of the check that opened it. Each ended: by
 * Done, by a scan off at a tool that runs on and off, with the record of that scan, not allowed, or by the reader's
 * timer at its limit; and the first session at each tool that runs on only was left to run to its limit,
 * with no end heard. None is open. A person the decider lets into no sample tool has no session, so the
 * set holds as many as the standings, waivers and certifications of the sample people allow.
 * Two sessions at one tool never overlap, those of an earlier load included. The sessions were opened and
 * ended at those past moments, so they are written as the check and the reader would have written them,
 * through the sessions' one writer of past sessions, and not through the check, which takes only the
 * moment now. A person the bench reader's key has opened a
 * session for already is given no more, so a second load adds nothing.
 */
final readonly class ToolSessionSamples implements SampleChapter
{
    /** How many days back the sessions go. */
    private const int DAYS_BACK = 60;

    /** How many sessions each sample person is given, at most. */
    private const int EACH = 3;

    /** The shortest session, in minutes. */
    private const int FEWEST_MINUTES = 12;

    /**
     * @param  AccessBenchFixture  $bench  The bench reader, its key and the sample tools.
     * @param  IntegrationKeyService  $keys  The bench reader's key.
     * @param  ToolSessions  $sessions  Whether sessions are kept yet, and the one writer of the past ones.
     * @param  AccessDecision  $decision  Whether a person was let into a tool at a moment.
     */
    public function __construct(
        private AccessBenchFixture $bench,
        private IntegrationKeyService $keys,
        private ToolSessions $sessions,
        private AccessDecision $decision,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'toolSessions';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'tool sessions over the past '.self::DAYS_BACK.' days, each opened by an allowed scan at the bench reader';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing is done through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Write each person's sessions, where the bench reader's key has opened none for them yet.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        if (! $this->sessions->kept()) {
            return 0;
        }
        $this->bench->reader();
        $this->bench->places();
        $this->bench->sessionTools();
        $key = $this->keys->liveKeyOf(AccessBenchFixture::KEY);
        $tools = $this->tools();
        if ($key === null || $tools === []) {
            return 0;
        }
        $chains = [];
        $taken = [];
        $leftToLimit = [];
        foreach ($tools as $tool) {
            $chains[$tool->id] = $tool->area_id === null || $tool->area === null ? new AreaChain([]) : $tool->area->chain();
        }
        $since = $context->now->modify('-'.(self::DAYS_BACK + 1).' days');
        $before = (new ToolSession)->newQuery()->where('integration_key_id', $key->id)->where('started_at', '>=', $since->format(IntegrationKey::MOMENT_FORMAT))->orderBy('id')->get();
        $served = [];
        foreach ($before as $session) {
            $taken[$session->tool_id][] = [$session->started_at->toDateTimeImmutable(), $session->ends_by->toDateTimeImmutable()];
            $leftToLimit[$session->tool_id] = $leftToLimit[$session->tool_id] ?? $session->ended_at === null;
            $served[$session->person_id] = true;
        }
        $served += array_fill_keys((new ToolSession)->newQuery()->where('integration_key_id', $key->id)->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, array_values($context->people)))->distinct()->pluck('person_id')->all(), true);
        $made = 0;
        foreach (array_values($context->people) as $index => $person) {
            if (isset($served[$person->id])) {
                continue;
            }
            $letIn = [];
            for ($n = 0; $n < self::EACH; $n++) {
                $daysBack = 1 + (($index * 7 + $n * 19) % (self::DAYS_BACK - 1));
                $at = $context->now->modify('-'.$daysBack.' days')->modify('-'.(($index + $n * 5) % 10).' hours')->modify('-'.(($index * 13 + $n * 29) % 60).' minutes');
                $minutes = self::FEWEST_MINUTES + (($index * 31 + $n * 47) % 150);
                for ($try = 0; $try < count($tools); $try++) {
                    $tool = $tools[($index + $n + $try) % count($tools)];
                    $limit = $at->modify('+'.$tool->sessionSeconds().' seconds');
                    $letIn[$tool->id] ??= $this->letIn($person, $tool, $chains[$tool->id], $context->now);
                    if (! $letIn[$tool->id] || self::overlaps($taken[$tool->id] ?? [], $at, $limit)) {
                        continue;
                    }
                    $leftOpen = $tool->sessionMode() === ToolSessionMode::OnOnly && ! ($leftToLimit[$tool->id] ?? false);
                    if ($leftOpen) {
                        $leftToLimit[$tool->id] = true;
                    }
                    $this->write($tool, $person, $key, $at, $limit, $minutes, $leftOpen, $index + $n);
                    $taken[$tool->id][] = [$at, $limit];
                    $made++;
                    break;
                }
            }
        }

        return $made;
    }

    /**
     * The sample tools that are not retired, by name.
     *
     * @return list<Tool>
     */
    private function tools(): array
    {
        $names = [AccessBenchFixture::LASER];
        foreach (AccessBenchFixture::PLACES as $inside) {
            foreach ($inside as $tools) {
                array_push($names, ...$tools);
            }
        }

        return array_values((new Tool)->newQuery()->with('area')->whereIn('name', $names)->whereNull('retired_at')->orderBy('name')->orderBy('id')->get()->all());
    }

    /**
     * Whether the one decider lets a person into a tool at a moment, on their badge.
     *
     * @param  Person  $person  The person.
     * @param  Tool  $tool  The tool.
     * @param  AreaChain  $chain  Its area and every area above it.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function letIn(Person $person, Tool $tool, AreaChain $chain, \DateTimeImmutable $at): bool
    {
        return $this->decision->decide(new AccessQuestion($person, $at, $chain->markAt($tool) === null, null, AccessCredentialType::Badge, null, $tool, $chain))->allowed;
    }

    /**
     * Write one session with the record of the check that opened it, and its end.
     *
     * @param  Tool  $tool  The tool.
     * @param  Person  $person  The person.
     * @param  IntegrationKey  $key  The bench reader's key.
     * @param  \DateTimeImmutable  $at  When it started.
     * @param  \DateTimeImmutable  $limit  When it ends by.
     * @param  int  $minutes  How long it ran, where it ended before its limit.
     * @param  bool  $leftToLimit  Whether no end was heard, so its limit ended it.
     * @param  int  $turn  Which of the ways to end it is taken: Done, a scan off, or the timer.
     */
    private function write(Tool $tool, Person $person, IntegrationKey $key, \DateTimeImmutable $at, \DateTimeImmutable $limit, int $minutes, bool $leftToLimit, int $turn): void
    {
        $opened = $this->record($tool, $person, $key, $at);
        if ($leftToLimit) {
            $this->sessions->writeEnded($tool, $person, $key, $opened, $at, $limit, null, null);

            return;
        }
        $reasons = $tool->sessionMode() === ToolSessionMode::OnAndOff
            ? [ToolSessionEndReason::Done, ToolSessionEndReason::ScannedOff, ToolSessionEndReason::TimeUp]
            : [ToolSessionEndReason::Done, ToolSessionEndReason::TimeUp];
        $reason = $reasons[$turn % count($reasons)];
        $ended = $reason === ToolSessionEndReason::TimeUp ? $limit : min($limit, $at->modify('+'.$minutes.' minutes'));
        $scannedOffBy = $reason === ToolSessionEndReason::ScannedOff ? $this->record($tool, $person, $key, $ended, AccessReason::SessionEnded) : null;
        $this->sessions->writeEnded($tool, $person, $key, $opened, $at, $limit, $reason, $ended, $scannedOffBy);
    }

    /**
     * The record of a check at a tool by the bench reader's key, at a moment: allowed, or for a scan off
     * not allowed, with its reason, as the check records one.
     *
     * @param  Tool  $tool  The tool.
     * @param  Person  $person  The person.
     * @param  IntegrationKey  $key  The bench reader's key.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  ?AccessReason  $reason  Why it was not allowed; null for an allowed check.
     */
    private function record(Tool $tool, Person $person, IntegrationKey $key, \DateTimeImmutable $at, ?AccessReason $reason = null): AccessRecord
    {
        $record = new AccessRecord([
            'integration_key_id' => $key->id,
            'action' => AccessAction::Start,
            'person_id' => $person->id,
            'credential_type' => AccessCredentialType::Badge,
            'allowed' => $reason === null,
            'reason' => $reason,
            'checked_at' => $at,
            'tool_id' => $tool->id,
            'area_id' => null,
            'class_pass_id' => null,
            'agreements_not_asked' => false,
        ]);
        $record->save();

        return $record;
    }

    /**
     * Whether a span overlaps any of some spans at one tool.
     *
     * @param  list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>  $spans  The spans already taken.
     * @param  \DateTimeImmutable  $from  The span's start.
     * @param  \DateTimeImmutable  $to  The span's end.
     */
    private static function overlaps(array $spans, \DateTimeImmutable $from, \DateTimeImmutable $to): bool
    {
        foreach ($spans as [$start, $end]) {
            if ($from < $end && $start < $to) {
                return true;
            }
        }

        return false;
    }
}
