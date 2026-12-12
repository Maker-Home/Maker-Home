<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Events\CourseRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\SettingsReader;
use App\Enums\Events\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Http\Requests\Courses\CourseFields;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\EventCategories\EventCategory;
use App\Models\People\Person;
use App\Services\Certifications\Certifications;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Services\People\PersonAgeService;
use App\Support\Courses\NewCourse;
use App\Support\Events\AgeWords;
use App\Support\Events\CourseDetails;
use App\Support\Events\PricingLevelInput;
use App\Support\Imports\CourseNameMatch;
use App\Support\Imports\GeneralEventMarks;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\ImportTally;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\People\AgeBand;
use App\Support\Refusal;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The course a source's event is a class of, made from the event where none exists (docs/design.md MIG-2,
 * MIG-6, CERT-3, CERT-11). It is asked only of an event not linked yet that nothing marks a general event
 * ({@see GeneralEventMarks}): its title is not listed, and it carries a tag and none of the listed tags.
 *
 * The courses in use whose name is the event's whole title, as it is compared ({@see CourseNameMatch}),
 * come first: exactly one is the course, whoever made it. Of several, those no link of the import names are
 * the ones a person made: exactly one of them is the course, and each the import made of that title is
 * listed once a run for an admin to retire; two or more leave the event a general event, as does a title
 * that only holds a course's name beside other words. Else a live link from the title as it is compared
 * gives the course an earlier run made, retired or renamed since or not, so nothing is made twice. Else a
 * course is made from the event, in a transaction of its own, and linked to the title: its name the title,
 * its description the event's, one pricing level with the event's two prices and no materials fee, the
 * event's seat limit as its seats, who can come as the event has it, its categories from the event's tags
 * ({@see ImportedEventCategories}), no length, and the agreements of its place asked. It is for 18 and over
 * (EVT-1): each age band as the bands are set when it is made (AGE-2) that starts below 18 gets the line
 * `notAtAll`, and each other band `alone`, the oldest always, since it holds every adult; a source gives
 * no age rule on an event. An admin's change
 * of the lines stands, since a later run never changes a course it finds (MIG-25). A refusal of any of it
 * makes nothing, and the event is listed not placed with its words.
 *
 * What a made course grants is read once, as it is made: the certifications the course certification map
 * names for the title, where it names it, an empty entry granting nothing; else the one certification in
 * use whose name is the same words as the title ({@see CourseNameMatch::sameWords()}), none or several
 * granting nothing and being listed. The map's entry is taken as drawn, a certification another course
 * grants moving to this one, but one deleted or one a course names for its teachers, each listed with why;
 * the same words never take one a course names for its teachers or one another course grants already. The event's hosts who are people
 * here are added to the course's instructors through the ordinary addition ({@see CourseInstructors::add()}),
 * which makes the course's certification for its teachers, carrying no permissions (CERT-12), and grants it;
 * this is the only moment the import adds to a course's list. Each course made is a line of the run, is
 * counted made, and is counted for the notice to the Membership role. A dry run makes it inside the run's
 * own transaction, which is rolled back, so its lines say what a real run would make.
 */
final readonly class CourseImport
{
    /** What the run lists of a title whose events are classes of the course a person made, beside one the import made. */
    public const string MADE_BY_PERSON = 'A course of this name was made by a person, so the events of this title are classes of that one. Retire the course the import made.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a course is made in. Its default connection is asked at each call.
     * @param  CourseNameMatch  $match  The courses in use an event's title names.
     * @param  CourseRepository  $repository  The facts of the course found or made.
     * @param  Courses  $courses  Makes the course.
     * @param  CourseInstructors  $instructors  Adds its first instructors.
     * @param  Certifications  $certifications  Sets the certification its classes grant.
     * @param  ImportLinks  $links  The link from a title to the course made for it.
     * @param  ImportedEventCategories  $categories  The categories the event's tags bring.
     * @param  SettingsReader  $settings  The course certification map.
     * @param  PersonAges  $ages  The age bands as they are set, which a made course's lines are given for.
     * @param  ValidationFactory  $validation  Holds what is read to the limits of a course's fields.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CourseNameMatch $match,
        private CourseRepository $repository,
        private Courses $courses,
        private CourseInstructors $instructors,
        private Certifications $certifications,
        private ImportLinks $links,
        private ImportedEventCategories $categories,
        private SettingsReader $settings,
        private ValidationFactory $validation,
        private PersonAges $ages,
    ) {}

    /**
     * The course an event not linked yet is a class of, found or made by the rule above.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, which the map is kept under.
     * @param  string  $externalId  The source's id for the event, which the line of a course made names.
     * @param  array{title: ?string, description: string, audience: EventAudience, memberPrice: ?Money, nonmemberPrice: ?Money, seats: ?int, tags: list<string>}  $wanted  What was read of the event.
     * @param  list<Person>  $hosts  The people here its hosts are, in the source's order.
     * @param  ImportTally  $tally  What the run has done.
     * @return CourseDetails|string|null The course; the reason none can be, listed on the event; null where
     *                                   the event is a general event after all.
     */
    public function courseFor(int $pluginId, string $sourceName, string $externalId, array $wanted, array $hosts, ImportTally $tally): CourseDetails|string|null
    {
        $title = $wanted['title'];
        if ($title === null || CourseNameMatch::normalized($title) === '') {
            return null;
        }
        $match = $this->match->of($title);
        $whole = $match['whole'];
        if (count($whole) === 1) {
            return $this->repository->find((string) array_key_first($whole));
        }
        if ($whole !== []) {
            return $this->amongSeveral($pluginId, $whole, $title, $tally);
        }
        if ($match['inParts'] !== []) {
            return null;
        }
        $link = $this->links->find($pluginId, ImportLinkType::Course, CourseNameMatch::normalized($title));
        if ($link !== null) {
            return $this->repository->getByKeys([$link->localId()])[$link->localId()] ?? null;
        }

        return $this->make($pluginId, $sourceName, $externalId, $title, $wanted, $hosts, $tally);
    }

    /**
     * Of several courses in use a title names whole, the one that no link of the import names, where there
     * is exactly one, with a line, once a run for the title, that the made ones are to be retired; null
     * where two or more are a person's, which leaves the event a general event.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  array<string, string>  $whole  Each course's name by its public id.
     * @param  string  $title  The title.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function amongSeveral(int $pluginId, array $whole, string $title, ImportTally $tally): ?CourseDetails
    {
        $ownIds = $this->personMade($pluginId, array_map(strval(...), array_keys($whole)));
        if (count($ownIds) !== 1) {
            return null;
        }
        $tally->differenceOnce(ImportTally::COURSE_TYPE, CourseNameMatch::normalized($title), self::MADE_BY_PERSON);

        return $this->repository->find($ownIds[0]);
    }

    /**
     * Of some courses, the public ids of those no live link of the import from a source names: the ones a
     * person made.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<string>  $courseIds  The courses' public ids.
     * @return list<string>
     */
    public function personMade(int $pluginId, array $courseIds): array
    {
        $made = array_values($this->links->linkedOfType($pluginId, ImportLinkType::Course));
        $keys = Course::query()->whereIn('public_id', $courseIds)->pluck('id', 'public_id')->all();

        return array_values(array_filter($courseIds, static fn (string $id): bool => ! in_array($keys[$id] ?? null, $made, true)));
    }

    /**
     * Make a course from an event, with what it grants and its first instructors, and link it to the title,
     * in one transaction: a refusal of any step makes nothing and is the reason.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  string  $externalId  The source's id for the event.
     * @param  string  $title  The event's title.
     * @param  array{title: ?string, description: string, audience: EventAudience, memberPrice: ?Money, nonmemberPrice: ?Money, seats: ?int, tags: list<string>}  $wanted  What was read of the event.
     * @param  list<Person>  $hosts  The people here its hosts are.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function make(int $pluginId, string $sourceName, string $externalId, string $title, array $wanted, array $hosts, ImportTally $tally): CourseDetails|string
    {
        $name = mb_substr(trim($title), 0, CourseFields::NAME_MAX);
        $rules = CourseFields::rules(true);
        $checked = $this->validation->make(
            ['name' => $name, 'description' => $wanted['description'], 'seats' => $wanted['seats']],
            ['name' => $rules['name'], 'description' => $rules['description'], 'seats' => $rules['seats']],
        );
        if ($checked->fails()) {
            return 'No course is made from it: '.$checked->errors()->first();
        }
        $bands = array_map(static fn (AgeBand $band): array => ['band' => $band, 'line' => $band->from < PersonAgeService::ADULT_AGE && $band->until !== null ? AgeLine::NotAtAll : AgeLine::Alone], $this->ages->listBands());
        $connection = $this->connections->connection();
        $level = $connection->transactionLevel();
        $connection->beginTransaction();
        try {
            [$categories, $categoryNotes] = $this->categories->of($wanted['tags']);
            $course = $this->courses->create(new NewCourse(
                name: $name,
                description: $wanted['description'],
                pricingLevels: [new PricingLevelInput(null, null, null, $wanted['memberPrice'], $wanted['nonmemberPrice'], null, null)],
                lengthSeconds: null,
                seats: $wanted['seats'],
                ageLines: array_map(static fn (array $band): array => ['fromAge' => $band['band']->from, 'line' => $band['line']], $bands),
                audience: $wanted['audience'],
                agreementsAsked: true,
                categoryIds: array_map(static fn (EventCategory $category): string => $category->public_id, $categories),
            ));
            if ($course instanceof Refusal) {
                $connection->rollBack();

                return 'No course is made from it: '.$course->message;
            }
            [$granted, $grantNotes] = $this->grant($course, $sourceName, $title);
            $notes = [];
            $added = 0;
            foreach ($hosts as $person) {
                $done = $this->instructors->add(null, $course, $person);
                if ($done instanceof Refusal) {
                    $notes[] = 'A host here is not one of the course\'s instructors: '.$done->message;
                } else {
                    $added++;
                }
            }
            $this->links->link($pluginId, ImportLinkType::Course, CourseNameMatch::normalized($title), $course->id);
            $connection->commit();
        } catch (\Throwable $thrown) {
            while ($connection->transactionLevel() > $level) {
                $connection->rollBack();
            }

            throw $thrown;
        }
        $tally->count(ImportOutcome::Made);
        $tally->madeCourse();
        $shown = static fn (?Money $price): string => $price === null ? 'none' : LedgerAmounts::words($price);
        $seats = $wanted['seats'] === null ? 'no seat limit' : "{$wanted['seats']} seats";
        $ages = AgeWords::of($bands);
        $who = $ages === [] ? 'any age' : lcfirst(implode(', ', $ages));
        $named = $categories === [] ? 'none' : implode(', ', array_map(static fn (EventCategory $category): string => $category->name, $categories));
        $grants = $granted === [] ? 'nothing' : implode(', ', $granted);
        $teachers = match ($added) {
            0 => 'no instructors',
            1 => '1 instructor',
            default => "{$added} instructors",
        };
        $tally->difference(ImportTally::COURSE_TYPE, $externalId, "A course named {$name} was made from this event and linked to its title: a member's price of {$shown($wanted['memberPrice'])} and a nonmember's price of {$shown($wanted['nonmemberPrice'])}, {$seats}, {$who}, categories {$named}, {$teachers}, and it grants {$grants}. Check its prices and seats, the ages it takes, what it grants, and who teaches it.");
        foreach ([...$grantNotes, ...$categoryNotes, ...$notes] as $note) {
            $tally->difference(ImportTally::COURSE_TYPE, $externalId, $note);
        }

        return $this->repository->find($course->public_id) ?? throw new \LogicException('A course made is on record.');
    }

    /**
     * Set what a course made from a title grants, in the open transaction: what the map names for the
     * title, each taken as drawn, from another course that grants it too, but one deleted or one a course
     * names for its teachers, each listed with why; else the one certification whose name is the same
     * words, among those no course grants or names for its teachers; else nothing, with a note why.
     *
     * @param  Course  $course  The course made.
     * @param  string  $sourceName  The source's name, which the map is kept under.
     * @param  string  $title  The title.
     * @return array{0: list<string>, 1: list<string>} The names of the certifications it grants, and the notes to list.
     */
    private function grant(Course $course, string $sourceName, string $title): array
    {
        $mapped = $this->mapped($sourceName, $title);
        $teachers = $this->forTeachers();
        if ($mapped !== null) {
            $chosen = [];
            $notes = [];
            $found = Certification::query()->whereIn('public_id', $mapped)->get()->keyBy('public_id')->all();
            foreach ($mapped as $id) {
                $certification = $found[$id] ?? null;
                $why = match (true) {
                    $certification === null => "The course certification map names {$id} for this title, which is no certification here, so the course does not grant it.",
                    $certification->retired_at !== null => "The course certification map names {$certification->name} for this title, which is deleted, so the course does not grant it.",
                    in_array($certification->id, $teachers, true) => "The course certification map names {$certification->name} for this title, which a course names for its teachers, so the course does not grant it.",
                    default => null,
                };
                if ($why === null) {
                    $chosen[$certification->id] = $certification;
                } else {
                    $notes[] = $why;
                }
            }
            $chosen = array_values($chosen);
        } else {
            $taken = [...$teachers, ...array_map(intval(...), Certification::query()->whereNotNull('course_id')->pluck('id')->all())];
            $chosen = Certification::query()->whereNull('retired_at')->whereNotIn('id', $taken)->orderBy('id')->get(['id', 'name'])
                ->filter(static fn (Certification $certification): bool => CourseNameMatch::sameWords($certification->name, $title))->values()->all();
            $notes = match (count($chosen)) {
                0 => ["The course grants no certification: no certification's name is the same words as the title. Name one in the course certification map or on the course."],
                1 => [],
                default => ['The course grants no certification: more than one certification\'s name is the same words as the title: '.implode(', ', array_map(static fn (Certification $certification): string => $certification->name, $chosen)).'. Name one in the course certification map or on the course.'],
            };
            $chosen = count($chosen) === 1 ? array_values($chosen) : [];
        }
        if ($chosen !== []) {
            $this->certifications->setGrantedByCourse($course->id, array_map(static fn (Certification $certification): int => $certification->id, $chosen), []);
        }

        return [array_map(static fn (Certification $certification): string => $certification->name, $chosen), $notes];
    }

    /**
     * The public ids the course certification map names for a title of a source, compared as titles are;
     * null where it does not name the title, and an empty list where it says the course grants nothing.
     *
     * @param  string  $sourceName  The source's name.
     * @param  string  $title  The title.
     * @return ?list<string>
     */
    private function mapped(string $sourceName, string $title): ?array
    {
        $entries = $this->settings->structured(ImportSettings::COURSE_CERTIFICATION_MAP)[$sourceName] ?? [];
        $compared = CourseNameMatch::normalized($title);
        foreach (is_array($entries) ? $entries : [] as $named => $ids) {
            if (CourseNameMatch::normalized((string) $named) === $compared && is_array($ids)) {
                return array_values(array_filter($ids, is_string(...)));
            }
        }

        return null;
    }

    /**
     * The row keys of the certifications a course names for its teachers, which no course grants (CERT-11).
     *
     * @return list<int>
     */
    private function forTeachers(): array
    {
        return array_values(array_map(intval(...), Course::query()->whereNotNull('instructor_certification_id')->pluck('instructor_certification_id')->all()));
    }
}
