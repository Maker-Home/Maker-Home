<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Sessions\WaitlistMode;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Certifications\Certifications;
use App\Services\Programs\ProgramCertifications;
use App\Services\Programs\Programs;
use App\Support\Certifications\CertificationDetails;
use App\Support\Sessions\AreaDetails;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\WaitlistSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * What the calendar costs as a page grows (docs/design.md EVT-2, EVT-3, EVT-12): what registering would
 * answer for each event, told to a signed-in caller as `yours`, is asked of the whole page at once, so the
 * list of a month of classes runs as many statements for fifty classes as for ten, for an admin with All
 * permissions and for a member, the whole month, the classes the member teaches and their own. The month
 * holds classes taught by the member and by another, registrations, a waiting list, a class whose program
 * requires a certification the member lacks, one whose requirement they have on its way, and one that
 * refreshes a certification they do not hold, so every check of registering is asked.
 *
 * Its test takes seconds and is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class CalendarStatementsTest extends WaitlistTestCase
{
    /** @var ?\ArrayObject<int, string> The statements run while counting; null while not counting. */
    private ?\ArrayObject $counted = null;

    #[Group('slow')]
    public function test_a_month_of_classes_runs_as_many_statements_for_fifty_classes_as_for_ten(): void
    {
        $this->settings->set(WaitlistSettings::MODE, WaitlistMode::Everyone->value);
        $member = $this->member();
        $teacher = $this->people->withSignIn();
        $other = $this->member();
        [$full] = $this->fullClass();
        $this->join($full, ['quantity' => 1], $this->signedIn(person: $member)[1])->assertStatus(201);
        $programs = $this->programs();
        $areas = [$this->ground->area(), $this->ground->area('Area two')];
        [, $admin] = $this->signedIn([Permission::SystemGlobalAdmin]);
        [, $own] = $this->signedIn(person: $member);
        DB::listen(function (QueryExecuted $query): void {
            $this->counted?->append($query->sql);
        });

        $this->classes(0, 10, $programs, $areas, $member, $teacher, $other);
        $ten = $this->measured($member, $admin, $own);
        $this->classes(10, 50, $programs, $areas, $member, $teacher, $other);
        $fifty = $this->measured($member, $admin, $own);

        $this->assertSame([11, 51], [$ten['items']['member month'], $fifty['items']['member month']], 'Every class of the month is listed, and the class with a waiting list.');
        $this->assertSame([11, 51], [$ten['items']['admin month'], $fifty['items']['admin month']]);
        $this->assertSame($ten['statements'], $fifty['statements'], 'Fifty classes run the statements of ten.');
    }

    /**
     * The four programs of the month: a free one for members whose classes grant a certification; one that
     * requires a certification nobody holds; one that refreshes a certification nobody holds; and one that
     * requires what the first grants.
     *
     * @return list<ProgramDetails>
     */
    private function programs(): array
    {
        $programs = [$this->ground->membersProgram($this->money(0), 3), $this->ground->membersProgram($this->money(0), 3), $this->ground->membersProgram($this->money(0), 3), $this->ground->twoPriceProgram($this->money(0), $this->money(1000), $this->money(0))];
        $records = array_map(fn (ProgramDetails $details): Program => $this->app->make(Programs::class)->record($details->id) ?? throw new \LogicException('The program is not on record.'), $programs);
        $granted = $this->certification('Granted by the first program', $records[0], null);
        $this->app->make(ProgramCertifications::class)->setRequired($records[1], [$this->certification('Held by nobody', null, null)]);
        $this->certification('Refreshed by the third program', null, $records[2]);
        $this->app->make(ProgramCertifications::class)->setRequired($records[3], [$granted]);

        return $programs;
    }

    /**
     * A certification, granted by a program's classes or refreshed by one.
     *
     * @param  string  $name  Its name.
     * @param  ?Program  $grantedBy  The program whose completion grants it; null for none.
     * @param  ?Program  $refreshedBy  The program that refreshes it; null for none.
     */
    private function certification(string $name, ?Program $grantedBy, ?Program $refreshedBy): Certification
    {
        $methods = $refreshedBy === null ? [] : [RenewalMethod::RefresherProgram];

        return $this->app->make(Certifications::class)->create(new CertificationDetails($name.' '.bin2hex(random_bytes(3)), '', null, null, 60, 90, $methods, $grantedBy, $refreshedBy));
    }

    /**
     * Classes of the month, two a day, the programs in turn: the even ones taught by the member, the odd by
     * the teacher; another member registered for each of the first program's, and the member for every
     * other of them.
     *
     * @param  int  $from  The first session's number.
     * @param  int  $until  The number after the last.
     * @param  list<ProgramDetails>  $programs  The programs.
     * @param  array{0: AreaDetails, 1: AreaDetails}  $areas  The two areas, one for the afternoon and one for the evening.
     * @param  Person  $member  The member.
     * @param  Person  $teacher  The teacher.
     * @param  Person  $other  The other member.
     */
    private function classes(int $from, int $until, array $programs, array $areas, Person $member, Person $teacher, Person $other): void
    {
        for ($index = $from; $index < $until; $index++) {
            $start = $this->at(1 + intdiv($index, 2), $index % 2 === 0 ? 14 : 19);
            $session = $this->sessions->event('Class '.$index, [$this->category], SessionFixture::area($index % 2 === 0 ? $areas[0] : $areas[1]), $start, ['programId' => $programs[$index % 4]->id], instructors: [$index % 2 === 0 ? $member : $teacher]);
            if ($index % 4 === 0) {
                $this->registrations->registered($session, $other);
            }
            if ($index % 8 === 0) {
                $this->registrations->registered($session, $member);
            }
        }
        $this->work();
    }

    /**
     * The statements each list of the member's home runs, and how many sessions each answers, for an admin
     * with All permissions and for the member.
     *
     * @param  Person  $member  The member.
     * @param  array<string, string>  $admin  The admin's headers.
     * @param  array<string, string>  $own  The member's headers.
     * @return array{statements: array<string, int>, items: array<string, int>}
     */
    private function measured(Person $member, array $admin, array $own): array
    {
        $today = CarbonImmutable::now()->utc();
        // The test's own category keeps the month to its own classes, whatever other tests left in it.
        $span = 'from='.$today->format('Y-m-d').'&until='.$today->addDays(31)->format('Y-m-d').'&categoryId='.$this->category->id;
        $calls = ['month' => '&coming=true', 'teaching' => '&instructorId='.$member->public_id, 'mine' => '&coming=true&mine=true'];
        $measured = ['statements' => [], 'items' => []];
        foreach (['admin' => $admin, 'member' => $own] as $who => $headers) {
            foreach ($calls as $name => $query) {
                // The first call of a process reads what the process keeps for its life, such as the settings.
                $this->callOperation('GET', '/api/v1/sessions?'.$span.$query.'&limit=200', headers: $headers)->assertStatus(200);
                $this->counted = new \ArrayObject;
                $response = $this->callOperation('GET', '/api/v1/sessions?'.$span.$query.'&limit=200', headers: $headers)->assertStatus(200);
                $measured['statements'][$who.' '.$name] = count($this->counted);
                $measured['items'][$who.' '.$name] = count((array) $response->json('items'));
                $this->counted = null;
            }
        }

        return $measured;
    }
}
