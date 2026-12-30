<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\People\PersonAges;
use App\Contracts\Sessions\ProgramRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionRegistration;
use App\Http\Requests\Programs\ProgramFields;
use App\Models\Categories\Category;
use App\Models\Certifications\Certification;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Certifications\Certifications;
use App\Services\People\PersonAgeService;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\ImportTally;
use App\Support\Imports\LineDetails;
use App\Support\Imports\ProgramNameMatch;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\People\AgeBand;
use App\Support\Programs\NewProgram;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use App\Support\Sessions\AgeWords;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\ProgramDetails;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Finds the program a source's event is a session of by its whole title, or makes one from the event where none is in use (MIG-2, MIG-6, EVT-1, CERT-3, CERT-11).
 *
 * The type is the source's marks': an Event program for a title or tag the settings list or for no tag, a
 * class otherwise. Among the programs in use whose name is the whole title, exactly one is the program;
 * of several, the one a person made wins and each the import made is listed for an admin to retire, and
 * two or more a person made, or a title that only holds a program's name beside other words, make the
 * event a session of an Event program of its own. Else the live link from the title gives the program an
 * earlier run made, so nothing is made twice, and else a program is made in a transaction of its own and
 * linked to the title, with the event's title, description, two prices, seat limit, audience and categories
 * from its tags, an Event program needing at least one category; a class is for 18 and over by its age
 * lines, which an admin's later change of stands. What a made class grants is read once, as it is made:
 * the program certification map's entry for the title, else the one certification in use whose name is the
 * same words, none or several granting nothing and listed. The event's hosts who are people here become a
 * made class's first instructors as the import adds any host to a class's list, by the import's grant, and
 * their certification is placed once, as the class is made, in the area the category area map gives. A
 * refusal of any step makes nothing and is the reason listed on the session, and a dry run makes it in the
 * run's own rolled-back transaction, so its lines say what a real run would make.
 */
final readonly class ProgramImport
{
    /** Why an event whose title names several programs a person made, beside a class the import made of it, is not placed. */
    public const string SEVERAL = 'This event\'s title names more than one program here.';

    /** Why a session whose tags bring no category, and which no setting gives one, makes no program of type event. */
    public const string NO_CATEGORY = 'This event has no tag, and an event here names at least one category.';

    /** What the run lists of a title whose events are classes of the program a person made, beside one the import made. */
    public const string MADE_BY_PERSON = 'This program has the name of a program a person made here, so the events of this title are classes of that one.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a program is made in. Its default connection is asked at each call.
     * @param  ProgramNameMatch  $match  The programs in use a session's title names.
     * @param  ProgramRepository  $repository  The facts of the program found or made.
     * @param  Programs  $programs  Makes the program.
     * @param  ProgramInstructors  $instructors  Adds its first instructors.
     * @param  Certifications  $certifications  Sets the certification its classes grant.
     * @param  InstructorCertificationAreas  $teachersAreas  Places the certification of its teachers in its area.
     * @param  ImportLinks  $links  The link from a title to the program made for it.
     * @param  ImportedCategories  $categories  The categories the session's tags bring.
     * @param  SettingsReader  $settings  The program certification map.
     * @param  PersonAges  $ages  The age bands as they are set, which a made program's lines are given for.
     * @param  ValidationFactory  $validation  Holds what is read to the limits of a program's fields.
     * @param  ImportLinkColumns  $columns  Whether a link keeps the digest of what the import last wrote.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ProgramNameMatch $match,
        private ProgramRepository $repository,
        private Programs $programs,
        private ProgramInstructors $instructors,
        private Certifications $certifications,
        private InstructorCertificationAreas $teachersAreas,
        private ImportLinks $links,
        private ImportedCategories $categories,
        private SettingsReader $settings,
        private ValidationFactory $validation,
        private PersonAges $ages,
        private ImportLinkColumns $columns,
    ) {}

    /**
     * The program an event not linked yet is a class of, found or made by the rule above.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, which the map is kept under.
     * @param  string  $externalId  The source's id for the session, which the line of a program made names.
     * @param  array{title: ?string, description: string, audience: ProgramAudience, memberPrice: ?Money, nonmemberPrice: ?Money, seats: ?int, tags: list<string>}  $wanted  What was read of the session.
     * @param  list<Person>  $hosts  The people here its hosts are, in the source's order.
     * @param  ImportTally  $tally  What the run has done.
     * @param  ProgramType  $type  The type of a program made for it: an event where the source's marks say so, a class otherwise.
     * @param  ?Category  $untagged  The category a program of type event made from a session with no tag is given; null for none.
     * @return ProgramDetails|string The program; the reason none can be, listed on the session.
     */
    public function programFor(int $pluginId, string $sourceName, string $externalId, array $wanted, array $hosts, ImportTally $tally, ProgramType $type, ?Category $untagged = null): ProgramDetails|string
    {
        $title = $wanted['title'];
        if ($title === null || ProgramNameMatch::normalized($title) === '') {
            return 'This event has no title, which a program here is named by.';
        }
        $match = $this->match->of($title);
        $whole = $type === ProgramType::EventProgram ? $this->ofType($match['whole'], ProgramType::EventProgram) : $match['whole'];
        if (count($whole) === 1) {
            return $this->repository->find((string) array_key_first($whole)) ?? 'The program this event\'s title names is not on record.';
        }
        $found = $whole === [] ? null : $this->amongSeveral($pluginId, $whole, $title, $tally);
        if ($found !== null) {
            return $found;
        }
        // A title that names several programs a person made, or a program's name in parts alone, names none of
        // them: it is a program of type event of its own.
        if ($whole !== [] || $match['inParts'] !== []) {
            $type = ProgramType::EventProgram;
        }
        $link = $this->links->find($pluginId, ImportLinkType::Program, ProgramNameMatch::normalized($title));
        if ($link !== null) {
            $linked = $this->repository->getByKeys([$link->localId()])[$link->localId()] ?? null;
            // The class the import made of a title that now names several programs a person made is one of those to retire, never the place of another session.
            if ($whole !== [] && $linked?->isClass() === true) {
                return self::SEVERAL;
            }

            return $linked ?? 'The program made for this event\'s title is not on record.';
        }

        return $this->make($pluginId, $sourceName, $externalId, $title, $wanted, $type === ProgramType::ClassProgram ? $hosts : [], $tally, $type, $untagged);
    }

    /**
     * Of several programs in use a title names whole, the one that no link of the import names, where there
     * is exactly one, with a line, once a run for the title, that the made ones are to be retired; null where
     * two or more are a person's, or none, which leaves the session a program of type event of its own.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  array<string, string>  $whole  Each program's name by its public id.
     * @param  string  $title  The title.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function amongSeveral(int $pluginId, array $whole, string $title, ImportTally $tally): ?ProgramDetails
    {
        $ownIds = $this->personMade($pluginId, array_map(strval(...), array_keys($whole)));
        if (count($ownIds) !== 1) {
            return null;
        }
        $made = array_values(array_diff(array_map(strval(...), array_keys($whole)), $ownIds));
        $madeKey = count($made) === 1 ? Program::query()->where('public_id', $made[0])->value('id') : null;
        $tally->differenceOnce(ImportTally::PROGRAM_TYPE, ProgramNameMatch::normalized($title), self::MADE_BY_PERSON, new LineDetails($title, null, is_int($madeKey) ? PluginReferenceType::Program : null, is_int($madeKey) ? $madeKey : null, 'Retire the program the import made', ImportStepPlace::Here));

        return $this->repository->find($ownIds[0]);
    }

    /**
     * Of some programs, those of a type.
     *
     * @param  array<string, string>  $programs  Each program's name by its public id.
     * @param  ProgramType  $type  The type.
     * @return array<string, string> Those of the type, as given.
     */
    private function ofType(array $programs, ProgramType $type): array
    {
        if ($programs === []) {
            return [];
        }
        $kept = Program::query()->whereIn('public_id', array_map(strval(...), array_keys($programs)))->where('type', $type->value)->pluck('public_id')->all();

        return array_intersect_key($programs, array_flip(array_map(strval(...), $kept)));
    }

    /**
     * Of some programs, the public ids of those no live link of the import from a source names: the ones a
     * person made.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<string>  $programIds  The programs' public ids.
     * @return list<string>
     */
    public function personMade(int $pluginId, array $programIds): array
    {
        $made = array_values($this->links->linkedOfType($pluginId, ImportLinkType::Program));
        $keys = Program::query()->whereIn('public_id', $programIds)->pluck('id', 'public_id')->all();

        return array_values(array_filter($programIds, static fn (string $id): bool => ! in_array($keys[$id] ?? null, $made, true)));
    }

    /**
     * How a person comes to the sessions of a program the import makes or follows, from the source's session:
     * where either price is given, they register here, and a price not given is not offered; where neither
     * is, nobody registers (EVT-28).
     *
     * @param  ?Money  $memberPrice  The member's price given; null for none.
     * @param  ?Money  $nonmemberPrice  The nonmember's price given; null for none.
     */
    private static function registrationOf(?Money $memberPrice, ?Money $nonmemberPrice): SessionRegistration
    {
        return $memberPrice !== null || $nonmemberPrice !== null ? SessionRegistration::Here : SessionRegistration::None;
    }

    /**
     * Make a program from a session, with what it grants and its first instructors, and link it to the title,
     * in one transaction: a refusal of any step makes nothing and is the reason.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  string  $externalId  The source's id for the session.
     * @param  string  $title  The session's title.
     * @param  array{title: ?string, description: string, audience: ProgramAudience, memberPrice: ?Money, nonmemberPrice: ?Money, seats: ?int, tags: list<string>}  $wanted  What was read of the session.
     * @param  list<Person>  $hosts  The people here its hosts are, put on a class's list of instructors; none for an event.
     * @param  ImportTally  $tally  What the run has done.
     * @param  ProgramType  $type  Its type.
     * @param  ?Category  $untagged  The category a program of type event made from a session with no tag is given; null for none.
     */
    private function make(int $pluginId, string $sourceName, string $externalId, string $title, array $wanted, array $hosts, ImportTally $tally, ProgramType $type, ?Category $untagged): ProgramDetails|string
    {
        $name = mb_substr(trim($title), 0, ProgramFields::NAME_MAX);
        $rules = ProgramFields::rules(true);
        $checked = $this->validation->make(
            ['name' => $name, 'description' => $wanted['description'], 'seats' => $wanted['seats']],
            ['name' => $rules['name'], 'description' => $rules['description'], 'seats' => $rules['seats']],
        );
        if ($checked->fails()) {
            return 'No program is made from it: '.$checked->errors()->first();
        }
        $bands = array_map(static fn (AgeBand $band): array => ['band' => $band, 'line' => $band->from < PersonAgeService::ADULT_AGE && $band->until !== null ? AgeLine::NotAtAll : AgeLine::Alone], $this->ages->listBands());
        $connection = $this->connections->connection();
        $level = $connection->transactionLevel();
        $connection->beginTransaction();
        try {
            [$categories, $categoryNotes] = $wanted['tags'] === [] && $type === ProgramType::EventProgram && $untagged !== null ? [[$untagged], []] : $this->categories->of($wanted['tags']);
            // A program of type event is found on the calendar by its categories alone, so it names at least one.
            if ($categories === [] && $type === ProgramType::EventProgram) {
                $connection->rollBack();

                return self::NO_CATEGORY;
            }
            $program = $this->programs->create(new NewProgram(
                name: $name,
                description: $wanted['description'],
                pricingLevels: [new PricingLevelInput(null, null, null, $wanted['memberPrice'], $wanted['nonmemberPrice'], null, null)],
                lengthSeconds: null,
                seats: $wanted['seats'],
                ageLines: $type === ProgramType::ClassProgram ? array_map(static fn (array $band): array => ['fromAge' => $band['band']->from, 'line' => $band['line']], $bands) : [],
                type: $type,
                audience: $wanted['audience'],
                categoryIds: array_map(static fn (Category $category): string => $category->public_id, $categories),
                registration: self::registrationOf($wanted['memberPrice'], $wanted['nonmemberPrice']),
            ));
            if ($program instanceof Refusal) {
                $connection->rollBack();

                return 'No program is made from this event: '.$program->message;
            }
            [$granted, $grantNotes] = $type === ProgramType::ClassProgram ? $this->grant($program, $sourceName, $title) : [[], []];
            $notes = [];
            $added = 0;
            foreach ($hosts as $person) {
                $done = $this->instructors->addFromImport($program, $person);
                if ($done instanceof Refusal) {
                    $notes[] = 'A host here is not one of this program\'s instructors: '.$done->message;
                } else {
                    $added++;
                }
            }
            [$teachersArea, $areaNote] = $added > 0 ? $this->placeTeachers($sourceName, $program, $categories) : [null, null];
            if ($areaNote !== null) {
                $notes[] = $areaNote;
            }
            $programLink = $this->links->link($pluginId, ImportLinkType::Program, ProgramNameMatch::normalized($title), $program->id);
            if ($type === ProgramType::EventProgram) {
                $this->keepDigest($programLink, $program->id);
            }
            $connection->commit();
        } catch (\Throwable $thrown) {
            while ($connection->transactionLevel() > $level) {
                $connection->rollBack();
            }

            throw $thrown;
        }
        $tally->count(ImportOutcome::Made);
        $tally->madeProgram();
        $priced = static fn (?Money $price, string $who): string => $price === null ? "no {$who} price" : "a {$who} price of ".LedgerAmounts::words($price);
        $seats = $wanted['seats'] === null ? 'no seat limit' : "{$wanted['seats']} seats";
        $ages = $type === ProgramType::ClassProgram ? AgeWords::of($bands) : [];
        $who = $ages === [] ? 'any age' : lcfirst(implode(', ', $ages));
        $named = $categories === [] ? 'none' : implode(', ', array_map(static fn (Category $category): string => $category->name, $categories));
        $grants = $granted === [] ? 'nothing' : implode(', ', $granted);
        $teachers = match ($added) {
            0 => 'no instructors',
            1 => '1 instructor',
            default => "{$added} instructors",
        }.($added > 0 ? ', their certification in '.($teachersArea === null ? 'no area' : "the area {$teachersArea}") : '');
        $tally->difference(ImportTally::PROGRAM_TYPE, $externalId, "This program was made from an event at the source and linked to its title: {$priced($wanted['memberPrice'], 'member')} and {$priced($wanted['nonmemberPrice'], 'nonmember')}, {$seats}, {$who}, categories {$named}, {$teachers}, and it grants {$grants}.", details: new LineDetails($name, null, PluginReferenceType::Program, $program->id, 'Check its prices and seats, the ages it takes, what it grants, and who teaches it', ImportStepPlace::Here));
        foreach ([...$grantNotes, ...$categoryNotes, ...$notes] as $note) {
            $tally->difference(ImportTally::PROGRAM_TYPE, $externalId, $note, details: new LineDetails($name, null, PluginReferenceType::Program, $program->id, SessionImport::NOTHING_TO_DO));
        }

        return $this->repository->find($program->public_id) ?? throw new \LogicException('A program made is on record.');
    }

    /**
     * Bring a source's change to a program of type event the import made, in the open transaction: its name,
     * description, who it is for, its two prices, how a person comes by them (EVT-28), its seats and its
     * categories follow the source's session until one of them is changed here (MIG-6, MIG-25), as the digest
     * kept on the program's link says. Only what differs is sent, through the programs part's change, as the
     * import, so nothing is announced. A class, and a program a person made, which no link of the source
     * names, are never written. A tag that brings no category leaves the categories as they are, since a
     * program of type event names at least one.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ProgramDetails  $program  The session's program.
     * @param  array{title: ?string, description: string, audience: ProgramAudience, memberPrice: ?Money, nonmemberPrice: ?Money, seats: ?int, tags: list<string>}  $wanted  What was read of the session.
     * @param  ?Category  $untagged  The category a session with no tag is given; null for none.
     * @return bool|Refusal|null Whether it changed; null for a program changed here, which is left; the refusal of the change, with code `invalidArgument` for a value past a program's limits or the programs part's own.
     */
    public function follow(int $pluginId, ProgramDetails $program, array $wanted, ?Category $untagged): bool|Refusal|null
    {
        if ($program->isClass()) {
            return false;
        }
        $link = $this->links->to($pluginId, ImportLinkType::Program, $program->key);
        if ($link === null) {
            return false;
        }
        if ($this->columns->keepsDigest() && $link->written_digest !== null && ! hash_equals($link->written_digest, self::digestOf($program))) {
            return null;
        }
        $name = $wanted['title'] === null ? null : mb_substr(trim($wanted['title']), 0, ProgramFields::NAME_MAX);
        $rules = ProgramFields::rules(true);
        $checked = $this->validation->make(
            ['name' => $name ?? $program->name, 'description' => $wanted['description'], 'seats' => $wanted['seats']],
            ['name' => $rules['name'], 'description' => $rules['description'], 'seats' => $rules['seats']],
        );
        if ($checked->fails()) {
            return new Refusal(RefusalCode::InvalidArgument, (string) $checked->errors()->first(), 'A value the source gives is past the limits of a program.');
        }
        [$categories] = $wanted['tags'] === [] && $untagged !== null ? [[$untagged], []] : $this->categories->of($wanted['tags']);
        $keys = array_map(static fn (Category $category): int => $category->id, $categories);
        $had = $program->categoryKeys;
        sort($keys);
        sort($had);
        $levels = $program->pricingLevels;
        $level = $levels[0] ?? null;
        $same = static fn (?Money $a, ?Money $b): bool => $a?->amount === $b?->amount && $a?->currency === $b?->currency;
        $pricesDiffer = count($levels) !== 1 || ! $same($level?->memberPrice, $wanted['memberPrice']) || ! $same($level?->nonmemberPrice, $wanted['nonmemberPrice']);
        // How a person comes follows from the two prices, which the digest holds, so the digest leaves it out.
        $registration = self::registrationOf($wanted['memberPrice'], $wanted['nonmemberPrice']);
        $change = new ProgramChange(
            name: $name !== null && $name !== $program->name ? $name : null,
            description: $wanted['description'] !== $program->description ? $wanted['description'] : null,
            pricingLevels: $pricesDiffer ? [new PricingLevelInput($level?->id, $level?->name, $level?->description, $wanted['memberPrice'], $wanted['nonmemberPrice'], $level?->materialsFee, $level?->limit)] : null,
            lengthSecondsSent: false,
            lengthSeconds: null,
            seatsSent: $wanted['seats'] !== $program->seats,
            seats: $wanted['seats'],
            ageLines: null,
            audience: $wanted['audience'] !== $program->whoCanCome->audience ? $wanted['audience'] : null,
            categoryIds: $categories !== [] && $keys !== $had ? array_map(static fn (Category $category): string => $category->public_id, $categories) : null,
            registration: $registration !== $program->registration ? $registration : null,
        );
        $any = $change->name !== null || $change->description !== null || $change->pricingLevels !== null || $change->seatsSent || $change->audience !== null || $change->categoryIds !== null || $change->registration !== null;
        if ($any) {
            $changed = $this->programs->change(Program::query()->whereKey($program->key)->firstOrFail(), $change);
            if ($changed instanceof Refusal) {
                return $changed;
            }
        }
        $this->keepDigest($link, $program->key);

        return $any;
    }

    /**
     * Keep on a program's link the digest of the program as the import has just written it, in the open
     * transaction, where it differs from the one kept; nothing while none can be kept.
     *
     * @param  ImportLink  $link  The program's link.
     * @param  int  $programKey  The program's row key.
     */
    private function keepDigest(ImportLink $link, int $programKey): void
    {
        if (! $this->columns->keepsDigest()) {
            return;
        }
        $program = $this->repository->getByKeys([$programKey])[$programKey] ?? throw new \LogicException('A program the import writes is on record.');
        $digest = self::digestOf($program);
        if ($link->written_digest !== $digest) {
            $link->written_digest = $digest;
            $link->save();
        }
    }

    /**
     * The digest of what the import writes on a program of type event, as it stands here: a SHA-256 of a
     * fixed, ordered encoding of its name, description, who it is for, its pricing levels' two prices, its
     * seats and its categories' row keys sorted. Its age lines and anything else of it are left out, so a
     * change of them here does not stop the source's changes.
     *
     * @param  ProgramDetails  $program  The program.
     */
    private static function digestOf(ProgramDetails $program): string
    {
        $money = static fn (?Money $money): ?array => $money === null ? null : [$money->amount, $money->currency];
        $categories = $program->categoryKeys;
        sort($categories);
        $parts = [
            $program->name,
            $program->description,
            $program->whoCanCome->audience->value,
            array_map(static fn (PricingLevelDetails $level): array => [$money($level->memberPrice), $money($level->nonmemberPrice)], $program->pricingLevels),
            $program->seats,
            $categories,
        ];

        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Set what a program made from a title grants, in the open transaction: what the map names for the
     * title, each taken as drawn, from another program that grants it too, but one deleted or one a program
     * names for its teachers, each listed with why; else the one certification whose name is the same
     * words, among those no program grants or names for its teachers; else nothing, with a note why.
     *
     * @param  Program  $program  The program made.
     * @param  string  $sourceName  The source's name, which the map is kept under.
     * @param  string  $title  The title.
     * @return array{0: list<string>, 1: list<string>} The names of the certifications it grants, and the notes to list.
     */
    private function grant(Program $program, string $sourceName, string $title): array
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
                    $certification === null => "This program does not grant {$id}: the program certification map names it for its title, and it is no certification here.",
                    $certification->retired_at !== null => "This program does not grant {$certification->name}: the program certification map names it for its title, and it is deleted.",
                    in_array($certification->id, $teachers, true) => "This program does not grant {$certification->name}: the program certification map names it for its title, and a program names it for its teachers.",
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
            $taken = [...$teachers, ...array_map(intval(...), Certification::query()->whereNotNull('program_id')->pluck('id')->all())];
            $chosen = Certification::query()->whereNull('retired_at')->whereNotIn('id', $taken)->orderBy('id')->get(['id', 'name'])
                ->filter(static fn (Certification $certification): bool => ProgramNameMatch::sameWords($certification->name, $title))->values()->all();
            $notes = match (count($chosen)) {
                0 => ["This program grants no certification, since no certification's name is the same words as its title. Name one in the program certification map or on the program."],
                1 => [],
                default => ['This program grants no certification, since more than one certification\'s name is the same words as its title: '.implode(', ', array_map(static fn (Certification $certification): string => $certification->name, $chosen)).'. Name one in the program certification map or on the program.'],
            };
            $chosen = count($chosen) === 1 ? array_values($chosen) : [];
        }
        if ($chosen !== []) {
            $this->certifications->setGrantedByProgram($program->id, array_map(static fn (Certification $certification): int => $certification->id, $chosen), []);
        }

        return [array_map(static fn (Certification $certification): string => $certification->name, $chosen), $notes];
    }

    /**
     * Place the certification of a program's teachers, made with its first instructor, in the area it starts
     * in ({@see InstructorCertificationAreas::areaFor()}), in the open transaction: once, as the program is
     * made, and never again by the import.
     *
     * @param  string  $sourceName  The source's name, whose category area map is read.
     * @param  Program  $program  The program made.
     * @param  list<Category>  $categories  Its categories, in its order of them.
     * @return array{0: ?string, 1: ?string} The name of the area it is placed in, null for none; a note to list where the change was refused.
     */
    private function placeTeachers(string $sourceName, Program $program, array $categories): array
    {
        $key = Program::query()->whereKey($program->id)->value('instructor_certification_id');
        $certification = $key === null ? null : Certification::query()->find((int) $key);
        if ($certification === null) {
            return [null, null];
        }
        $area = $this->teachersAreas->areaFor($sourceName, $program->id, array_map(static fn (Category $category): string => $category->name, $categories));
        if ($area === null) {
            return [null, null];
        }
        $placed = $this->teachersAreas->place($certification, $area);
        if ($placed instanceof Refusal) {
            return [null, "The certification of this program's instructors is in no area: {$placed->message}"];
        }

        return [$area->name, null];
    }

    /**
     * The public ids the program certification map names for a title of a source, compared as titles are;
     * null where it does not name the title, and an empty list where it says the program grants nothing.
     *
     * @param  string  $sourceName  The source's name.
     * @param  string  $title  The title.
     * @return ?list<string>
     */
    private function mapped(string $sourceName, string $title): ?array
    {
        $entries = $this->settings->structured(ImportSettings::PROGRAM_CERTIFICATION_MAP)[$sourceName] ?? [];
        $compared = ProgramNameMatch::normalized($title);
        foreach (is_array($entries) ? $entries : [] as $named => $ids) {
            if (ProgramNameMatch::normalized((string) $named) === $compared && is_array($ids)) {
                return array_values(array_filter($ids, is_string(...)));
            }
        }

        return null;
    }

    /**
     * The row keys of the certifications a program names for its teachers, which no program grants (CERT-11).
     *
     * @return list<int>
     */
    private function forTeachers(): array
    {
        return array_values(array_map(intval(...), Program::query()->whereNotNull('instructor_certification_id')->pluck('instructor_certification_id')->all()));
    }
}
