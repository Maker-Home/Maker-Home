<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportLinkKind;
use App\Enums\Integrations\ImportKind;
use App\Enums\Memberships\Standing;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Services\Memberships\StandingService;
use App\Support\Imports\ImportTally;
use Psr\Clock\ClockInterface;

/**
 * A run's comparison with its source (docs/design.md MIG-3, MIG-6): counts by kind on both sides, so a
 * person can accept the mirror, read as the run ends, before a dry run's work is undone, so a dry run
 * compares what a real one would leave.
 *
 * For each kind the mirror holds: how many distinct records the source gave, against how many of them are linked
 * here; for a whole run, also how many linked here the source no longer gave. Where its people carry
 * chat accounts, how many did against how many of those people are tied to theirs here. For memberships, the same
 * by each plan the source's plans map to, and, where the source gives a standing, the memberships of
 * each plan and standing at the source against those here whose standing, derived now, is the same. A
 * line whose two figures differ is a difference that matters; the records the run could not place are
 * listed apart. So that a line that differs names its records, each membership whose standing here is
 * not the one the source gives, and each record linked here that a whole run did not find at the source,
 * is listed beside them as a difference, by the person here it is about (MIG-3, ruling 8).
 */
final readonly class ImportComparison
{
    /**
     * @param  ImportLinks  $links  The links.
     * @param  StandingService  $standings  Each membership's standing now.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ImportLinks $links,
        private StandingService $standings,
        private ClockInterface $clock,
    ) {}

    /**
     * The comparison's lines, in order.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportTally  $tally  What the run read and did.
     * @param  bool  $wholeRun  Whether the run read the whole source, not one person.
     * @return list<array{measure: string, source: int, here: int}>
     */
    public function rows(int $providerId, ImportTally $tally, bool $wholeRun): array
    {
        $rows = [];
        $kinds = [
            [ImportLinkKind::Person, $tally->readOf(ImportKind::People)],
            [ImportLinkKind::Household, array_map(strval(...), array_keys($tally->households()))],
            [ImportLinkKind::Membership, $tally->readOf(ImportKind::Memberships)],
        ];
        foreach ($kinds as [$linkKind, $read]) {
            $rows[] = ['measure' => self::kindName($linkKind), 'source' => count(array_unique($read)), 'here' => $this->links->countLinked($providerId, $linkKind, $read)];
            if ($wholeRun) {
                $gone = $this->links->notAmong($providerId, $linkKind, $read);
                $rows[] = ['measure' => self::kindName($linkKind).' here that the source no longer gives', 'source' => 0, 'here' => count($gone)];
                $this->listGone($linkKind, $gone, $tally);
            }
        }

        $chat = $tally->chatAccounts();
        if ($chat['read'] > 0) {
            $rows[] = ['measure' => 'chat accounts', 'source' => $chat['read'], 'here' => $chat['tied']];
        }

        return [...$rows, ...$this->byPlan($tally)];
    }

    /**
     * The memberships by plan, and by plan and standing where the source gives one.
     *
     * @param  ImportTally  $tally  What the run read.
     * @return list<array{measure: string, source: int, here: int}>
     */
    private function byPlan(ImportTally $tally): array
    {
        $read = $tally->memberships();
        $membershipIds = array_values(array_filter(array_map(static fn (array $one): ?int => $one['membershipId'], $read), static fn (?int $id): bool => $id !== null));
        /** @var list<Membership> $memberships */
        $memberships = array_values(Membership::query()->whereIn('id', $membershipIds)->get()->all());
        // The plans the source's plans map to, and the plans of the memberships linked here, so a plan changed at the source shows on both lines.
        $planIds = array_values(array_unique([
            ...array_filter(array_map(static fn (array $one): ?int => $one['planId'], $read), static fn (?int $id): bool => $id !== null),
            ...array_map(static fn (Membership $membership): int => $membership->plan_id, $memberships),
        ]));
        if ($planIds === []) {
            return [];
        }
        $plans = Plan::query()->whereIn('id', $planIds)->orderBy('name')->orderBy('id')->get();
        $standings = $this->standings->standingsAt($memberships, \DateTimeImmutable::createFromInterface($this->clock->now()));
        $onPlan = [];
        $holders = [];
        foreach ($memberships as $membership) {
            $onPlan[$membership->id] = $membership->plan_id;
            $holders[$membership->id] = $membership->person_id;
        }

        $rows = [];
        foreach ($plans as $plan) {
            $source = 0;
            $here = 0;
            $byStanding = [];
            foreach ($read as $one) {
                $linkedHere = $one['membershipId'] !== null && ($onPlan[$one['membershipId']] ?? null) === $plan->id;
                if ($one['planId'] !== $plan->id && ! $linkedHere) {
                    continue;
                }
                $source += $one['planId'] === $plan->id ? 1 : 0;
                $here += $linkedHere ? 1 : 0;
                if ($one['standing'] !== null) {
                    $byStanding[$one['standing']->value] ??= ['source' => 0, 'here' => 0];
                    $byStanding[$one['standing']->value]['source'] += $one['planId'] === $plan->id ? 1 : 0;
                    $hereStanding = $linkedHere ? ($standings[$one['membershipId']] ?? null) : null;
                    if ($hereStanding === $one['standing']) {
                        $byStanding[$one['standing']->value]['here']++;
                    } elseif ($hereStanding !== null && $one['planId'] === $plan->id) {
                        $tally->difference(ImportKind::Memberships->value, $one['reference'], "It stands {$hereStanding->value} here, and the source gives it as {$one['standing']->value}.", $holders[$one['membershipId']] ?? null);
                    }
                }
            }
            $rows[] = ['measure' => "memberships on {$plan->name}", 'source' => $source, 'here' => $here];
            foreach (Standing::cases() as $standing) {
                if (isset($byStanding[$standing->value])) {
                    $rows[] = ['measure' => "memberships on {$plan->name} that are {$standing->value}", 'source' => $byStanding[$standing->value]['source'], 'here' => $byStanding[$standing->value]['here']];
                }
            }
        }

        return $rows;
    }

    /**
     * List each record linked here that the source no longer gave in a whole run that read it to the
     * end, by the person here it is about, for an admin to settle: the import ends nothing by itself
     * (ruling 8 of the gap rulings). A membership the run ended because its holder moved to another plan
     * at the source is listed where it was ended, not again here.
     *
     * @param  ImportLinkKind  $kind  The kind.
     * @param  list<ImportLink>  $gone  The links the source no longer gave.
     * @param  ImportTally  $tally  What the run did.
     */
    private function listGone(ImportLinkKind $kind, array $gone, ImportTally $tally): void
    {
        $listedAs = match ($kind) {
            ImportLinkKind::Person => ImportKind::People->value,
            ImportLinkKind::Household => ImportTally::HOUSEHOLD_KIND,
            ImportLinkKind::Membership => ImportKind::Memberships->value,
        };
        $people = match ($kind) {
            ImportLinkKind::Person => [],
            ImportLinkKind::Household => Household::query()->whereKey(array_map(static fn (ImportLink $link): ?int => $link->household_id, $gone))->pluck('payer_person_id', 'id')->all(),
            ImportLinkKind::Membership => Membership::query()->whereKey(array_map(static fn (ImportLink $link): ?int => $link->membership_id, $gone))->pluck('person_id', 'id')->all(),
        };
        foreach ($gone as $link) {
            if ($kind === ImportLinkKind::Membership && $tally->wasEnded($link->localId())) {
                continue;
            }
            $personId = $kind === ImportLinkKind::Person ? $link->person_id : ($people[$link->localId()] ?? null);
            $tally->difference($listedAs, $link->source_reference, 'The source no longer gives it; the import ends nothing here for it, so it waits for an admin to settle.', is_int($personId) ? $personId : null);
        }
    }

    /**
     * How a kind is named in a line.
     *
     * @param  ImportLinkKind  $kind  The kind.
     */
    private static function kindName(ImportLinkKind $kind): string
    {
        return match ($kind) {
            ImportLinkKind::Person => 'people',
            ImportLinkKind::Household => 'households',
            ImportLinkKind::Membership => 'memberships',
        };
    }
}
