<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Services\Certifications\Certifications;
use App\Services\Courses\Courses;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\CertificationDocuments;
use App\Services\Documents\DocumentBook;
use App\Support\ActedBy;
use App\Support\Documents\DocumentWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;

/**
 * The sample documents a certification and a course carry (docs/design.md CNT-7), made at the end of a load,
 * once the Shop steward holds their role ({@see IncludedSourceSamples}): the table saw's certification, the wood
 * shop's, carries its procedure, written by the Shop steward from the certification as a steward writes one, for
 * its holders; and the woodshop's safety course carries a handout, for members. Each is made where its record
 * carries none, so a second load makes nothing.
 */
final readonly class AttachedDocumentSamples
{
    /** The sample certification that carries a procedure, by its name in the set's words. */
    private const string CERTIFICATION = 'Table saw';

    /** The sample course that carries a handout, by its key in the set's words: the woodshop's safety class. */
    private const string COURSE = 'woodshopSafety';

    /** The procedure: its title and its body. */
    private const array PROCEDURE = ['Table saw procedure', "# Before you start\n\n- Check that the blade guard and the riving knife are on.\n- Set the blade a little above the stock.\n\n# While you cut\n\n- Stand to the side of the blade.\n- Use a push stick for every cut narrower than a hand.\n"];

    /** The handout: its title and its body. */
    private const array HANDOUT = ['Woodshop safety handout', "# What we cover\n\n- The guards of each machine and what each one does.\n- Where to stand, and how to stop a machine.\n\nBring closed shoes and safety glasses.\n"];

    /**
     * @param  CertificationDocuments  $fromCertification  Makes a document from a certification, as its steward does.
     * @param  DocumentBook  $documents  Makes the handout.
     * @param  AttachedDocuments  $attached  What each record carries already, and the course's list.
     * @param  Certifications  $certifications  The certification, by its name.
     * @param  Courses  $courses  The course that carries the handout.
     */
    public function __construct(
        private CertificationDocuments $fromCertification,
        private DocumentBook $documents,
        private AttachedDocuments $attached,
        private Certifications $certifications,
        private Courses $courses,
    ) {}

    /**
     * Make the procedure and the handout, each where its record carries none.
     *
     * @param  SampleContext  $context  The load.
     * @return int How many records were made.
     */
    public function made(SampleContext $context): int
    {
        if (! $this->attached->isThere()) {
            return 0;
        }
        $certification = $this->certifications->named(self::CERTIFICATION);
        if ($certification === null) {
            return 0;
        }
        $made = 0;
        if (($this->attached->ofCertifications([$certification->id])[$certification->id] ?? []) === []) {
            $steward = $context->people[IncludedSourceSamples::STEWARD] ?? null;
            $by = $steward === null ? ActedBy::person($context->admin()) : ActedBy::person($steward);
            self::accepted($this->fromCertification->create($certification, new DocumentWriting(...self::PROCEDURE), CertificationDocuments::holdersOf($certification), $by));
            $made++;
        }
        $facts = $context->courses[self::COURSE] ?? null;
        $course = $facts === null ? null : $this->courses->record($facts->id);
        if ($course !== null && ($this->attached->ofCourses([$course->id])[$course->id] ?? []) === []) {
            // Members read it, until a document can be for the people registered for the course.
            $handout = self::accepted($this->documents->create(new DocumentWriting(...self::HANDOUT), new PeopleSetChoice(PeopleSetKey::GoodStanding), false, ActedBy::person($context->admin())));
            self::accepted($this->attached->setOnCourse($course, [$handout]) ?? $handout);
            $made++;
        }

        return $made;
    }

    /**
     * An answer that is no refusal.
     *
     * @param  Document|Refusal  $answer  The answer.
     *
     * @throws \LogicException When it is a refusal, which a sample never is.
     */
    private static function accepted(Document|Refusal $answer): Document
    {
        return $answer instanceof Refusal ? throw new \LogicException('A sample document was refused: '.$answer->message) : $answer;
    }
}
