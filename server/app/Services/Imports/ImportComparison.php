<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportLinkKind;
use App\Enums\Integrations\ImportKind;
use App\Enums\Memberships\Standing;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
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
 * listed apart.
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
                $rows[] = ['measure' => self::kindName($linkKind).' here that the source no longer gives', 'source' => 0, 'here' => $this->links->countNotAmong($providerId, $linkKind, $read)];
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
        foreach ($memberships as $membership) {
            $onPlan[$membership->id] = $membership->plan_id;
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
