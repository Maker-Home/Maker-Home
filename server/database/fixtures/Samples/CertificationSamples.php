<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\EventGround\AgeLine;
use App\Enums\Permissions\GivenWithin;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Access\PlaceAgeLines;
use App\Services\Access\PlaceRequirements;
use App\Services\Areas\Areas;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationPermissions;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\CertificationSources;
use App\Services\Courses\CourseCertifications;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Services\Tools\Tools;
use App\Support\ActedBy;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Certifications\CertificationFacts;
use App\Support\Certifications\CertificationPermissionSet;
use App\Support\Refusal;
use App\Support\Requirements\RequirementToSet;
use Database\Fixtures\AccessBenchFixture;

/**
 * The sample set's certifications (docs/design.md CERT-1, CERT-4, CERT-6, CERT-7, CERT-9): one for the
 * orientation and one for each of the shops' machines, each managed from the sample area the machine
 * stands in, or from none, with the courses that grant and refresh them; and holdings of them, granted
 * by hand through the walk, so that today some are current, some due for renewal, some expired, some
 * lapsed, one renewed early and one revoked. The orientation's own list asks an access card alone, and the
 * site lists the liability waiver and the ID check, so each holder is given what they lack of its joined list
 * before it is granted ({@see SampleRequirements}). The sample places require them ({@see REQUIREMENTS}), and the table saw carries age lines ({@see AGE_LINES}). The short-lived resin printer gives every state in the small
 * set too; the long-lived ones give the rest in the whole set.
 *
 * The sample areas are the access bench's, made here where they are not there yet. The certifications are
 * known by their names: once the first, the orientation, is there, a load makes none and grants nothing.
 * The orientation is granted by the sample orientation course, whose instructors see every member who has
 * not completed it (EVT-1).
 *
 * At the end of each load, one adult member who holds no role ({@see GUIDE}) is on the orientation course's
 * instructors, added as the samples add one, and its instructor certification carries, within the course,
 * what a guide does for the members they see (PRM-5, CERT-11), set as a system admin sets it: certifications
 * at edit, for the grant, and recording and reading a person's ID checks. Nothing of members by level,
 * agreements, documents or cards, and nothing everywhere. A second load finds both as they are and
 * changes nothing.
 */
final readonly class CertificationSamples implements SampleChapter
{
    /**
     * Each certification, by its key: its name, its description, the sample area it is managed from or
     * none, its validity period in days or none, the days before the end renewal opens, the days after it
     * that it can be renewed, the ways it renews, the course that grants it and the one that refreshes it
     * by their keys in {@see SampleSetWords::COURSES} or none, whether it is granted by hand, and whether
     * it was deleted.
     *
     * @var array<string, array{0: string, 1: string, 2: ?string, 3: ?int, 4: int, 5: int, 6: list<RenewalMethod>, 7: ?string, 8: ?string, 9: bool, 10: bool}>
     */
    public const array CERTIFICATIONS = [
        'orientation' => ['Orientation', 'The doors, the house rules, the fire exits and who to ask. Everyone takes it on their first night.', AccessBenchFixture::READER_AREA, null, 60, 90, [], self::ORIENTATION_COURSE, null, true, false],
        'woodSafety' => ['Wood shop safety', 'General safety in the wood shop: eye and ear protection, dust collection and the emergency stops.', 'Wood shop', 365, 60, 90, [RenewalMethod::Course, RenewalMethod::Grant], 'woodshopSafety', null, true, false],
        'tableSaw' => ['Table saw', 'The guard, the riving knife, the push sticks and where to stand.', 'Wood shop', 365, 60, 90, [RenewalMethod::Grant], null, null, true, false],
        'jointerPlanerBandsaw' => ['Jointer, planer and bandsaw', 'Feeding stock safely through the jointer, the planer and the bandsaw.', 'Wood shop', 730, 60, 90, [RenewalMethod::Course], 'jointerPlanerBandsaw', null, false, false],
        'laserCutter' => ['Laser cutter', 'Materials that may and may not go in, focusing, the air assist and the fire watch.', null, 180, 30, 60, [RenewalMethod::RefresherCourse, RenewalMethod::Grant], 'laserOrientation', 'laserOrientation', true, false],
        'migWelder' => ['MIG welder', 'Setting up the MIG welder, the screens and the gloves, and laying a bead on steel.', 'Welding shop', 365, 60, 90, [RenewalMethod::Grant], 'migWelding', null, true, false],
        'metalLathe' => ['Metal lathe', 'Chucking work, speeds and feeds, and never leaving the chuck key in.', 'Welding shop', 180, 30, 30, [RenewalMethod::Course, RenewalMethod::Grant], 'lathe101', null, true, false],
        'printer' => ['3D printer', 'Slicing a model, loading filament and starting a print on the shared printers.', 'Electronics lab', null, 60, 90, [], 'printerOrientation', null, true, false],
        'embroidery' => ['Embroidery machine', 'Threading the multi-needle embroidery machine, hooping and running a design.', 'Textiles', null, 60, 90, [], 'embroidery', null, true, false],
        'resinPrinter' => ['Resin printer', 'Gloves, resin handling and the wash and cure station. Renewed each month.', 'Electronics lab', 30, 7, 7, [RenewalMethod::Grant], null, null, true, false],
        'routerTable' => ['Router table', 'The old router table, sold when the new one came.', 'Wood shop', 365, 60, 90, [RenewalMethod::Grant], null, null, true, true],
    ];

    /**
     * Each holding, in turn to the adults, those on record longest first: the certification's key, how many days ago
     * it was granted, how many days ago it was renewed or never, and how many days ago it was revoked or
     * never. A holding granted before the walk began is left out of a load whose walk is shorter.
     *
     * @var list<array{0: string, 1: int, 2: ?int, 3: ?int}>
     */
    public const array HOLDINGS = [
        ['orientation', 50, null, null],
        ['resinPrinter', 5, null, null],
        ['resinPrinter', 26, null, null],
        ['resinPrinter', 33, null, null],
        ['resinPrinter', 45, null, null],
        ['resinPrinter', 52, 25, null],
        ['orientation', 40, null, null],
        ['migWelder', 40, null, 10],
        ['woodSafety', 30, null, null],
        ['orientation', 30, null, null],
        ['tableSaw', 20, null, null],
        ['printer', 15, null, null],
        ['orientation', 12, null, null],
        ['embroidery', 8, null, null],
        ['tableSaw', 330, null, null],
        ['laserCutter', 160, null, null],
        ['laserCutter', 200, null, null],
        ['laserCutter', 300, null, null],
        ['tableSaw', 340, 20, null],
        ['metalLathe', 100, null, null],
    ];

    /**
     * Members trained on the bench's tools, by their roster number: each is granted, the given number of
     * days ago, every certification of their list they have never held, and a load over a database loaded
     * before grants at its end what they still have never held, so that the one decider lets them into some
     * sample tools and the tool sessions have someone to show ({@see ToolSessionSamples}). Each is
     * an adult member in good standing in the small set and the whole one, given none of these by
     * {@see self::HOLDINGS}: the first holds the orientation from there and is trained on the 3D printer, which
     * the electronics lab and its bench ask; the second takes the orientation and the embroidery machine,
     * which the textiles room and its sewing room ask.
     *
     * @var array<int, array{0: int, 1: list<string>}>
     */
    public const array TRAINED = [
        0 => [45, ['orientation', 'printer']],
        50 => [45, ['orientation', 'embroidery']],
    ];

    /**
     * What the sample places require, by the certification's key: the site marks the orientation as
     * required, so it is required to enter (MEM-5), and the building marks it too, so the building's door
     * asks it in place of one of the certifications attached inside the building (CERT-2); the wood shop has
     * its safety attached, and each machine lists its own. The areas' are set on every load, so a load over
     * an older one marks the site too.
     *
     * @var array{areas: array<string, list<array{0: string, 1: bool}>>, tools: array<string, list<string>>}
     */
    public const array REQUIREMENTS = [
        'areas' => [
            AccessBenchFixture::SITE => [['orientation', true]],
            AccessBenchFixture::READER_AREA => [['orientation', true]],
            'Wood shop' => [['woodSafety', false]],
        ],
        'tools' => [
            'Table saw' => ['tableSaw'],
            'Bandsaw' => ['jointerPlanerBandsaw'],
            'Jointer' => ['jointerPlanerBandsaw'],
            'Planer' => ['jointerPlanerBandsaw'],
            'MIG welder' => ['migWelder'],
            'Metal lathe' => ['metalLathe'],
            '3D printer' => ['printer'],
            'Embroidery machine' => ['embroidery'],
        ],
    ];

    /**
     * The sample tools' age lines, by the age each band starts at (AGE-4): the table saw is closed to
     * anyone under 16 and open to 16 and 17 with a guardian. Every other band and tool reads alone.
     *
     * @var array<string, array<int, AgeLine>>
     */
    public const array AGE_LINES = [
        'Table saw' => [0 => AgeLine::NotAtAll, 16 => AgeLine::WithGuardian],
    ];

    /**
     * What a sample course requires before registering, by its key in {@see SampleSetWords::COURSES}: the
     * jointer, planer and bandsaw class asks the wood shop safety that the woodshop safety class grants
     * (CERT-5).
     *
     * @var array<string, list<string>>
     */
    public const array REQUIRED_BEFORE = [
        'jointerPlanerBandsaw' => ['woodSafety'],
    ];

    /** The sample course whose instructors onboard new members, by its key in {@see SampleSetWords::COURSES}. */
    public const string ORIENTATION_COURSE = 'newMemberOrientation';

    /** The roster number of the sample guide: an adult member in good standing who signs in and holds no role. */
    public const int GUIDE = 72;

    /**
     * The permissions the orientation course's instructor certification holds within the course: reading the
     * course's certification and its holdings and granting what the course grants, recording and reading a
     * person's ID checks, and setting the fields the course lists for its students.
     */
    public const array GUIDE_PERMISSIONS = [
        Permission::CertificationsCertificationView,
        Permission::CertificationsCertificationHoldingView,
        Permission::CertificationsCertificationHoldingCreate,
        Permission::MembersCourseFieldEdit,
        Permission::MembersIdentityCheckCreate,
        Permission::MembersIdentityCheckView,
    ];

    /** The note of a sample grant. */
    private const string NOTE = 'Checked one to one at the machine.';

    /** The reason of the sample revocation. */
    private const string REASON = 'Welded without the screens up after a warning.';

    /**
     * @param  AccessBenchFixture  $bench  Makes the sample areas where they are not there yet.
     * @param  Areas  $areas  Takes a sample area for update.
     * @param  SampleAreas  $sampleAreas  Finds each sample area by its name, wherever it now stands.
     * @param  Courses  $courses  Finds each sample course.
     * @param  Certifications  $certifications  Finds and makes the certifications.
     * @param  CertificationHoldings  $holdings  Grants and revokes them.
     * @param  PlaceRequirements  $requirements  Puts them on the sample places.
     * @param  Tools  $tools  Finds each sample tool by its name.
     * @param  CourseCertifications  $courseCertifications  Puts what a sample course requires on it.
     * @param  SampleRequirements  $sampleRequirements  Gives a person what a certification asks before it is granted.
     * @param  PlaceAgeLines  $ageLines  Puts the age lines on the sample tools.
     * @param  CourseInstructors  $courseInstructors  Puts the sample guide on the orientation course's instructors.
     * @param  CertificationPermissions  $permissions  Sets what that course's instructor certification carries.
     * @param  CertificationSources  $sources  What the orientation's instructor certification carries apart, read before it is set again.
     */
    public function __construct(
        private AccessBenchFixture $bench,
        private Areas $areas,
        private SampleAreas $sampleAreas,
        private Courses $courses,
        private Certifications $certifications,
        private CertificationHoldings $holdings,
        private PlaceRequirements $requirements,
        private Tools $tools,
        private CourseCertifications $courseCertifications,
        private SampleRequirements $sampleRequirements,
        private PlaceAgeLines $ageLines,
        private CourseInstructors $courseInstructors,
        private CertificationPermissions $permissions,
        private CertificationSources $sources,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'certifications';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'certifications and who holds them';
    }

    /**
     * Make the sample areas where they are not there yet, and the certifications where the first is not.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        $first = self::CERTIFICATIONS['orientation'][0];
        $existing = $this->existing();
        if (array_filter($existing, static fn (Certification $certification): bool => $certification->name === $first) !== []) {
            $this->requireOfAreas($context, $this->inUse($existing), false);

            return 0;
        }
        $this->bench->places();
        $made = 0;
        $byKey = [];
        foreach (self::CERTIFICATIONS as $key => [$name, $description, $areaName, $validity, $opens, $after, $methods, $courseKey, $refresherKey, $byHand, $deleted]) {
            $area = $areaName === null ? null : $this->sampleAreas->named($areaName);
            $certification = $this->certifications->create(new CertificationFacts(
                $name,
                $description,
                $area === null ? null : $this->areas->inUseForUpdate($area->public_id),
                $validity,
                $opens,
                $after,
                $methods,
                $this->course($context, $courseKey),
                $this->course($context, $refresherKey),
                $byHand,
                requirements: self::ownRequirements($key),
            ));
            if ($deleted) {
                $this->certifications->delete($certification);
            }
            $made++;
            $byKey[$key] = $certification;
        }
        $this->require($context, $byKey);

        return $made;
    }

    /**
     * A sample certification's own list of requirements, set as it is made (CERT-15): the orientation asks an
     * access card alone; every other asks nothing of its own.
     *
     * @param  string  $key  Its key in {@see Certifications}.
     * @return list<RequirementToSet>
     */
    private static function ownRequirements(string $key): array
    {
        return $key === 'orientation' ? [new RequirementToSet(RequirementType::Credential, null, CredentialAccepts::AccessCard)] : [];
    }

    /**
     * Put the sample requirements on the sample places, the sample age lines on the sample tools, and the
     * requirements on the sample course that requires one.
     *
     * @param  SampleContext  $context  The load, whose courses a requirement names.
     * @param  array<string, Certification>  $byKey  The certifications made, by their key in {@see Certifications}.
     *
     * @throws \LogicException When a setting is refused, which the samples never ask.
     */
    private function require(SampleContext $context, array $byKey): void
    {
        $this->requireOfAreas($context, $byKey, true);
        $of = static fn (string $key): string => ($byKey[$key] ?? throw new \LogicException("No sample certification {$key}."))->public_id;
        foreach (self::REQUIREMENTS['tools'] as $toolName => $lines) {
            $tool = $this->tools->named($toolName) ?? throw new \LogicException("No sample tool {$toolName}.");
            self::accepted($this->requirements->setForTool($tool, array_map($of, $lines)));
        }
        foreach (self::AGE_LINES as $toolName => $lines) {
            $tool = $this->tools->named($toolName) ?? throw new \LogicException("No sample tool {$toolName}.");
            $given = [];
            foreach ($lines as $fromAge => $line) {
                $given[] = ['fromAge' => $fromAge, 'line' => $line];
            }
            self::accepted($this->ageLines->setForTool($tool, $given));
        }
        foreach (self::REQUIRED_BEFORE as $courseKey => $lines) {
            $course = $this->course($context, $courseKey);
            if ($course !== null) {
                $this->courseCertifications->setRequired($course, array_map(static fn (string $key): Certification => $byKey[$key] ?? throw new \LogicException("No sample certification {$key}."), $lines));
            }
        }
    }

    /**
     * Put what the sample areas require on them, as {@see REQUIREMENTS} has it, and on the site its list of
     * requirements (ACC-30): the liability waiver, then the ID check. Where a list is as it is already, nothing is
     * written. On a load over an older one, an area that is gone or retired, or a line whose certification is
     * gone, is passed over.
     *
     * @param  SampleContext  $context  The load, whose waiver the site lists.
     * @param  array<string, Certification>  $byKey  The certifications in use, by their key in {@see Certifications}.
     * @param  bool  $made  Whether this load made the areas and the certifications, when each is there.
     *
     * @throws \LogicException When a setting is refused, which the samples never ask.
     */
    private function requireOfAreas(SampleContext $context, array $byKey, bool $made): void
    {
        $placeAgreement = $context->agreements[SampleAgreements::WAIVER] ?? null;
        foreach (self::REQUIREMENTS['areas'] as $areaName => $lines) {
            $area = $this->sampleAreas->named($areaName);
            if ($area === null || $area->retired_at !== null) {
                if ($made) {
                    throw new \LogicException("No sample area {$areaName}.");
                }

                continue;
            }
            $certifications = [];
            foreach ($lines as [$key, $required]) {
                if (isset($byKey[$key])) {
                    $certifications[] = ['certificationId' => $byKey[$key]->public_id, 'required' => $required];
                } elseif ($made) {
                    throw new \LogicException("No sample certification {$key}.");
                }
            }
            $requirements = $areaName !== AccessBenchFixture::SITE || $placeAgreement === null ? null : [
                ['type' => RequirementType::Agreement, 'documentId' => $placeAgreement->public_id, 'accepts' => null],
                ['type' => RequirementType::IdentityCheck, 'documentId' => null, 'accepts' => null],
            ];
            self::accepted($this->requirements->setForArea($area, $certifications, $requirements));
        }
    }

    /**
     * The sample certifications in use, by their key, each the first in use of its name.
     *
     * @param  list<Certification>  $existing  The sample certifications there, deleted ones too.
     * @return array<string, Certification>
     */
    private function inUse(array $existing): array
    {
        $byKey = [];
        foreach (self::CERTIFICATIONS as $key => [$name]) {
            foreach ($existing as $certification) {
                if ($certification->name === $name && $certification->retired_at === null) {
                    $byKey[$key] = $certification;

                    break;
                }
            }
        }

        return $byKey;
    }

    /**
     * Stop at a refusal the samples never meet.
     *
     * @template TAnswer of object
     *
     * @param  TAnswer|Refusal  $answer  What a service answered.
     * @return TAnswer
     *
     * @throws \LogicException When it refused.
     */
    private static function accepted(object $answer): object
    {
        if ($answer instanceof Refusal) {
            throw new \LogicException("A sample requirement was refused: {$answer->devMessage}");
        }

        return $answer;
    }

    /**
     * The grants, renewals and revocation, each at its moment, where this load made the certifications.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        $existing = $this->existing();
        if ($this->holdings->anyOf($existing)) {
            return [];
        }
        $byName = [];
        foreach ($existing as $certification) {
            $byName[$certification->name] = $certification->public_id;
        }
        $adults = array_values(array_filter(SampleRoster::of($context->size), static fn (SamplePerson $sample): bool => $sample->age >= 18));
        // Those on record from the walk's start come first, so the holdings granted long ago have a holder.
        usort($adults, static fn (SamplePerson $one, SamplePerson $other): int => [$one->joins, $one->number] <=> [$other->joins, $other->number]);
        $actions = [];
        foreach (self::HOLDINGS as $index => [$key, $grantedAgo, $renewedAgo, $revokedAgo]) {
            $sample = $adults[$index % count($adults)];
            $certificationId = $byName[self::CERTIFICATIONS[$key][0]] ?? null;
            $granted = $context->now->modify("-{$grantedAgo} days");
            if ($certificationId === null || $granted <= $context->at(max(0.0, $sample->joins)) || $granted <= $context->walkStart) {
                continue;
            }
            unset($holding);
            $holding = null;
            $actions[] = new SampleAction($granted, $this->key(), function () use ($context, $sample, $certificationId, &$holding): int {
                [$holding, $checked] = $this->grant($context, $sample, $certificationId);

                return $holding === null ? 0 : 2 + $checked;
            });
            if ($renewedAgo !== null) {
                $actions[] = new SampleAction($context->now->modify("-{$renewedAgo} days"), $this->key(), function () use ($context, $sample, $certificationId): int {
                    [$renewed, $checked] = $this->grant($context, $sample, $certificationId);

                    return $renewed === null ? 0 : 1 + $checked;
                });
            }
            if ($revokedAgo !== null) {
                $actions[] = new SampleAction($context->now->modify("-{$revokedAgo} days"), $this->key(), function () use ($context, &$holding): int {
                    if ($holding instanceof CertificationHolding) {
                        $this->holdings->revoke($holding, ActedBy::person($context->admin()), self::REASON);
                    }

                    return 0;
                });
            }
        }
        $roster = [];
        foreach ($adults as $sample) {
            $roster[$sample->number] = $sample;
        }
        foreach (self::TRAINED as $number => [$grantedAgo, $keys]) {
            $sample = $roster[$number] ?? null;
            $granted = $context->now->modify("-{$grantedAgo} days");
            if ($sample === null || $granted <= $context->at(max(0.0, $sample->joins)) || $granted <= $context->walkStart) {
                continue;
            }
            $certificationIds = self::idsOf($byName, $keys);
            $actions[] = new SampleAction($granted, $this->key(), fn (): int => $this->train($context, $sample, $certificationIds));
        }

        return $actions;
    }

    /**
     * Grant each trained member what they have never held of their list, so that a database loaded before
     * they were trained has them too and its tool sessions are made at the next load; then put the sample
     * guide on the orientation course's instructors and set what its instructor certification carries,
     * where either is not so yet. Nothing else here follows the clock: where each holding stands is worked
     * out when asked.
     *
     * @param  SampleContext  $context  The load.
     *
     * @throws \LogicException When a grant, the addition or the set is refused, which the samples never ask.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $byName = [];
        foreach ($this->existing() as $certification) {
            $byName[$certification->name] = $certification->public_id;
        }
        $trained = 0;
        foreach (SampleRoster::of($context->size) as $sample) {
            if (isset(self::TRAINED[$sample->number])) {
                $trained += $this->train($context, $sample, self::idsOf($byName, self::TRAINED[$sample->number][1]));
            }
        }

        return $trained + $this->guide($context);
    }

    /**
     * Put the sample guide on the orientation course's instructors and set what its instructor
     * certification carries, where an earlier load has not.
     *
     * @param  SampleContext  $context  The load.
     *
     * @throws \LogicException When the addition or the set is refused.
     */
    private function guide(SampleContext $context): int
    {
        $course = $this->course($context, self::ORIENTATION_COURSE);
        $guide = $context->people[self::GUIDE] ?? null;
        if ($course === null || ! $guide instanceof Person) {
            return 0;
        }
        $added = $this->courseInstructors->add(null, $course, $guide);
        if ($added instanceof Refusal) {
            throw new \LogicException("The sample orientation course refused its guide: {$added->devMessage}");
        }
        $course->refresh();
        $certification = $course->instructor_certification_id === null ? null : ($this->certifications->byKeys([$course->instructor_certification_id])[$course->instructor_certification_id] ?? null);
        // A certification set by an earlier load, before it carried setting a course's fields, is set again.
        $carried = $certification === null ? 0 : count(array_intersect(array_map(static fn (Permission $permission): string => $permission->value, $this->sources->heldOfEach([$certification->id])[$certification->id] ?? []), array_map(static fn (Permission $permission): string => $permission->value, self::GUIDE_PERMISSIONS)));
        if ($certification === null || $certification->retired_at !== null || ($this->permissions->carries($certification) && $carried === count(self::GUIDE_PERMISSIONS))) {
            return 0;
        }
        $set = $this->permissions->set($certification, new CertificationPermissionSet(self::GUIDE_PERMISSIONS, GivenWithin::Course), ActedBy::person($context->admin()));
        if ($set instanceof Refusal) {
            throw new \LogicException("The sample guide's certification refused what it carries: {$set->devMessage}");
        }

        return 1;
    }

    /**
     * Grant a trained member each certification of their list they have never held, revoked ones counted as
     * held, so that an admin's revocation is left as it is ({@see self::TRAINED}).
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  The trained member.
     * @param  list<string>  $certificationIds  The certifications' public ids.
     * @return int How many records were made.
     */
    private function train(SampleContext $context, SamplePerson $sample, array $certificationIds): int
    {
        $person = $context->people[$sample->number] ?? null;
        if (! $person instanceof Person) {
            return 0;
        }
        $made = 0;
        foreach ($certificationIds as $certificationId) {
            $certification = $this->certifications->inUseForUpdate($certificationId);
            if ($certification === null || $this->holdings->recordsOf([$person->id], [$certification->id]) !== []) {
                continue;
            }
            [$holding, $checked] = $this->grant($context, $sample, $certificationId);
            $made += $holding === null ? 0 : 2 + $checked;
        }

        return $made;
    }

    /**
     * The public ids of the sample certifications of some keys that are there.
     *
     * @param  array<string, string>  $byName  Each certification there, by its name, to its public id.
     * @param  list<string>  $keys  The certifications' keys in {@see self::CERTIFICATIONS}.
     * @return list<string>
     */
    private static function idsOf(array $byName, array $keys): array
    {
        return array_values(array_filter(array_map(static fn (string $key): ?string => $byName[self::CERTIFICATIONS[$key][0]] ?? null, $keys)));
    }

    /**
     * The sample certifications already there, deleted ones too.
     *
     * @return list<Certification>
     */
    private function existing(): array
    {
        $names = array_column(self::CERTIFICATIONS, 0);

        return array_values(array_filter(
            AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->certifications->page($page, null)),
            static fn (Certification $certification): bool => in_array($certification->name, $names, true),
        ));
    }

    /**
     * Grant a sample person a certification by hand, as the sample admin, giving them first what its joined
     * list asks that they lack ({@see SampleRequirements}); nothing where that cannot be given.
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  Who is granted it.
     * @param  string  $certificationId  The certification's public id.
     * @return array{0: ?CertificationHolding, 1: int} The holding, null where the person is not there yet or cannot be given what it asks; and how many records were made before it.
     *
     * @throws \LogicException When the grant is refused, which the sample plan never asks.
     */
    private function grant(SampleContext $context, SamplePerson $sample, string $certificationId): array
    {
        $person = $context->people[$sample->number] ?? null;
        $certification = $this->certifications->inUseForUpdate($certificationId);
        if (! $person instanceof Person || $certification === null) {
            return [null, 0];
        }
        $checked = $this->sampleRequirements->before($person, [$certification], $context->admin());
        if ($checked === null) {
            return [null, 0];
        }
        $holding = $this->holdings->grant($person, $certification, GrantMethod::Hand, ActedBy::person($context->admin()), self::NOTE);
        if ($holding instanceof Refusal) {
            throw new \LogicException("A sample grant was refused: {$holding->devMessage}");
        }

        return [$holding, $checked];
    }

    /**
     * A sample course by its key; null for none, or one not there.
     *
     * @param  SampleContext  $context  The load.
     * @param  ?string  $key  Its key in {@see SampleSetWords::COURSES}; null for none.
     */
    private function course(SampleContext $context, ?string $key): ?Course
    {
        $facts = $key === null ? null : ($context->courses[$key] ?? null);

        return $facts === null ? null : $this->courses->record($facts->id);
    }
}
