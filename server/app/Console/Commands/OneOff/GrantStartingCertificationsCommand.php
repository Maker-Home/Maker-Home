<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\Commands\Db\LoadSamplesCommand;
use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Services\Certifications\CarriedPermissionGrants;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Imports\ImportLinks;
use App\Services\Programs\ProgramInstructorCheck;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;

/**
 * Grants every member the import brought the tour and orientation certifications a new member would have
 * had to earn, so on the day the doors change over no existing member is refused (docs/design.md MIG-24),
 * and announces it to nobody (MIG-22). It is run by a person, once, after the import.
 *
 * Who is granted: each person who is a member now, in good standing or in grace (MEM-6), as the people
 * sets say, and whom a person's record of an import leads to by a link that has not ended. A member who
 * joined here is left out, and counted. Each is granted each certification named as an import grants one
 * ({@see CertificationHoldings::grantFromImport()}): by the method `import`, by nobody, its period starting
 * today, with no ID check asked (CERT-15). A person who holds it or ever held it is left as they are, so a
 * second run grants nothing again and nothing revoked is given back. Each person's grants are one
 * transaction of their own, so a failure leaves the others' standing and a second run finishes the rest.
 *
 * It takes no certification but the two it names. Before anything is read or written, dry run or not, it
 * refuses an id that names no certification or a deleted one, one id given for both, a certification any
 * program names as its instructor certification, retired or not (CERT-11), since granting it makes
 * teachers, and a certification that carries any permission as stored (PRM-7). Should a certification come
 * to carry one, or be deleted, while the run writes, the grant refuses it, and the run stops there and
 * grants nothing more.
 * It prints one line a certification: how many are granted it, how many hold or held it already, and how
 * many members were left out because no import brought them. No person's name or address is printed.
 *
 *     mh oneoff grant-starting-certifications --tour=<certification id> --orientation=<certification id>
 *         What would be granted
 *     mh oneoff grant-starting-certifications --tour=<certification id> --orientation=<certification id> --dry-run=no --for=<person id>
 *         Grant them
 *     mh oneoff grant-starting-certifications --orientation=<certification id>
 *         Only the orientation
 */
#[Signature('mh:oneoff:grant-starting-certifications {--tour= : The public id of the tour\'s certification} {--orientation= : The public id of the orientation\'s certification}')]
#[Description('Grant every member the import brought the tour and orientation certifications, silently')]
final class GrantStartingCertificationsCommand extends OneOffCommand
{
    /** The set of people who are granted, where an import brought them: every member now. */
    private const PeopleSetKey MEMBERS = PeopleSetKey::GoodStandingOrGrace;

    /** The two options, each naming one certification, in the order they are granted. */
    private const array OPTIONS = ['tour', 'orientation'];

    /** How many people are looked up and granted at a time. */
    private const int PAGE = 200;

    /**
     * Artisan makes every command when it starts, before a run is asked for, and the certifications
     * part's services need the master key, so they are made when the script runs, as
     * {@see LoadSamplesCommand} makes its fixtures.
     *
     * @param  Container  $container  Makes the services the run uses.
     */
    public function __construct(private readonly Container $container)
    {
        parent::__construct();
    }

    /**
     * Check what was named, count who would be granted, and, when told to, grant them.
     *
     * @param  OneOffRun  $run  The run.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $named = $this->named();
        if (is_string($named)) {
            $this->error($named.' Nothing was done.');

            return self::FAILURE;
        }
        foreach ($named as $option => $certification) {
            $this->line("--{$option}: {$certification->name} ({$certification->public_id})");
        }

        [$toGrant, $already, $leftOut] = $this->plan($named);
        $planned = [];
        foreach ($named as $option => $certification) {
            $planned[$option] = 0;
            foreach ($toGrant as $grants) {
                $planned[$option] += isset($grants['certifications'][$option]) ? 1 : 0;
            }
        }
        $rows = [];
        foreach ($named as $option => $certification) {
            $rows[] = ["--{$option}", $certification->name, (string) $planned[$option], (string) $already[$option], (string) $leftOut];
        }
        if (array_sum($planned) === 0) {
            $this->table(['Option', 'Certification', 'To grant', 'Hold or held it', 'Not brought by an import'], $rows);
            $this->countLines($named, $planned, $already, $leftOut, $run->dryRun);
            $this->line('Nothing to change.');

            return self::SUCCESS;
        }
        if (! $this->confirmChanges($run, ['Option', 'Certification', 'To grant', 'Hold or held it', 'Not brought by an import'], $rows)) {
            $this->countLines($named, $planned, $already, $leftOut, true);

            return self::SUCCESS;
        }

        $granted = array_fill_keys(array_keys($named), 0);
        foreach (array_chunk($toGrant, self::PAGE) as $page) {
            foreach ($page as $grants) {
                $refused = $this->grantOne($grants['person'], $grants['certifications'], $granted, $already);
                if ($refused !== null) {
                    $this->error('Stopped: '.$refused->message);
                    $this->countLines($named, $granted, $already, $leftOut, false);
                    $this->error('Nothing more was granted.');

                    return self::FAILURE;
                }
            }
        }
        $this->countLines($named, $granted, $already, $leftOut, false);

        return self::SUCCESS;
    }

    /**
     * The certifications named, by their option, or why the run is refused.
     *
     * @return array<string, Certification>|string
     */
    private function named(): array|string
    {
        $ids = [];
        foreach (self::OPTIONS as $option) {
            $value = $this->option($option);
            $id = is_string($value) ? trim($value) : '';
            if ($id !== '') {
                $ids[$option] = $id;
            }
        }
        if ($ids === []) {
            return 'Name the tour\'s certification, the orientation\'s, or both.';
        }
        if (isset($ids['tour'], $ids['orientation']) && $ids['tour'] === $ids['orientation']) {
            return '--tour and --orientation name the same certification. Name each once.';
        }
        $named = [];
        foreach ($ids as $option => $id) {
            $certification = $this->certifications()->record($id);
            if ($certification === null || $certification->retired_at !== null) {
                return "--{$option}: no certification on file has the id {$id}, or it was deleted.";
            }
            $named[$option] = $certification;
        }
        $forTeachers = $this->instructors()->instructorCertificationKeys(array_values(array_map(static fn (Certification $certification): int => $certification->id, $named)));
        foreach ($named as $option => $certification) {
            if (in_array($certification->id, $forTeachers, true)) {
                return "--{$option}: a program names {$certification->name} as its instructor certification, so granting it would make teachers.";
            }
            if ($this->carried()->carries($certification)) {
                return "--{$option}: {$certification->name} carries permissions, so granting it to every member would give them those permissions.";
            }
        }

        return $named;
    }

    /**
     * Who would be granted what: each member an import brought, a page at a time, with the certifications
     * they neither hold nor ever held; how many hold or held each; and how many members no import brought.
     *
     * @param  array<string, Certification>  $named  The certifications, by their option.
     * @return array{0: list<array{person: Person, certifications: array<string, Certification>}>, 1: array<string, int>, 2: int}
     */
    private function plan(array $named): array
    {
        $certificationKeys = array_values(array_map(static fn (Certification $certification): int => $certification->id, $named));
        $toGrant = [];
        $already = array_fill_keys(array_keys($named), 0);
        $leftOut = 0;
        foreach (array_chunk($this->sets()->people(new PeopleSetChoice(self::MEMBERS)), self::PAGE) as $page) {
            $byKey = [];
            foreach ($page as $person) {
                $byKey[$person->id] = $person;
            }
            $brought = $this->links()->broughtAmong(array_keys($byKey));
            $leftOut += count($byKey) - count($brought);
            $records = $this->holdings()->recordsOf($brought, $certificationKeys);
            foreach ($brought as $personKey) {
                $held = [];
                foreach ($records[$personKey] ?? [] as $record) {
                    $held[$record->holding->certification_id] = true;
                }
                $wanted = [];
                foreach ($named as $option => $certification) {
                    if (isset($held[$certification->id])) {
                        $already[$option]++;
                    } else {
                        $wanted[$option] = $certification;
                    }
                }
                if ($wanted !== []) {
                    $toGrant[] = ['person' => $byKey[$personKey], 'certifications' => $wanted];
                }
            }
        }

        return [$toGrant, $already, $leftOut];
    }

    /**
     * Grant one person their certifications, in one transaction of their own, as an import grants one.
     *
     * @param  Person  $person  The person.
     * @param  array<string, Certification>  $certifications  What to grant, by its option.
     * @param  array<string, int>  $granted  How many are granted each, by its option; added to.
     * @param  array<string, int>  $already  How many hold or held each, by its option; added to where a holding came since the plan.
     * @return ?Refusal The grant's refusal of a certification that came to carry permissions or was deleted; null where none.
     */
    private function grantOne(Person $person, array $certifications, array &$granted, array &$already): ?Refusal
    {
        $today = $this->holdings()->today();

        return $this->database()->transaction(function () use ($person, $certifications, $today, &$granted, &$already): ?Refusal {
            foreach ($certifications as $option => $certification) {
                $made = $this->holdings()->grantFromImport($person, $certification, $today);
                if ($made instanceof Refusal) {
                    return $made;
                }
                if ($made) {
                    $granted[$option]++;
                } else {
                    $already[$option]++;
                }
            }

            return null;
        });
    }

    /**
     * Print one line a certification: how many are, or would be, granted it, how many hold or held it,
     * and how many members no import brought.
     *
     * @param  array<string, Certification>  $named  The certifications, by their option.
     * @param  array<string, int>  $granted  How many are, or would be, granted each, by its option.
     * @param  array<string, int>  $already  How many hold or held each, by its option.
     * @param  int  $leftOut  How many members no import brought.
     * @param  bool  $wouldBe  Whether nothing was written, so the count is of who would be granted.
     */
    private function countLines(array $named, array $granted, array $already, int $leftOut, bool $wouldBe): void
    {
        foreach ($named as $option => $certification) {
            $this->info("{$certification->name}: ".($wouldBe ? 'to grant' : 'granted')." {$granted[$option]}, hold or held it already {$already[$option]}, members left out because no import brought them {$leftOut}.");
        }
    }

    /**
     * Finds each certification named.
     */
    private function certifications(): Certifications
    {
        return $this->container->make(Certifications::class);
    }

    /**
     * Whether a program names a certification for its teachers.
     */
    private function instructors(): ProgramInstructorCheck
    {
        return $this->container->make(ProgramInstructorCheck::class);
    }

    /**
     * Whether a certification carries any permission.
     */
    private function carried(): CarriedPermissionGrants
    {
        return $this->container->make(CarriedPermissionGrants::class);
    }

    /**
     * Who is a member now.
     */
    private function sets(): PeopleSets
    {
        return $this->container->make(PeopleSets::class);
    }

    /**
     * Which people an import brought.
     */
    private function links(): ImportLinks
    {
        return $this->container->make(ImportLinks::class);
    }

    /**
     * Who holds or held each certification, and the grants.
     */
    private function holdings(): CertificationHoldings
    {
        return $this->container->make(CertificationHoldings::class);
    }

    /**
     * Each person's grants, in one transaction.
     */
    private function database(): ConnectionInterface
    {
        return $this->container->make(ConnectionInterface::class);
    }
}
