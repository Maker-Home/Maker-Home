<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\Agreements\AgreementRepository;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Models\Courses\Course;
use App\Models\Documents\Document;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Documents\AttachedDocuments;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use Tests\Support\Agreements\TestAgreements;

/**
 * A class whose course asks an agreement to be signed (docs/design.md CNT-7): the course set to ask the agreement or
 * not, and given one agreement nobody has signed, past the operations; and a document signed for a person, or for
 * them by a guardian, as the portal records it.
 */
trait CourseAgreementsAsked
{
    /**
     * Make a class's course ask the agreement or not, and carry one new agreement, the laser safety rules.
     *
     * @param  Event  $class  The class.
     * @param  Course  $course  Its course.
     * @param  bool  $placeAgreement  Whether its course asks the agreement.
     * @return Document The agreement it carries.
     */
    protected function askCourseAgreement(Event $class, Course $course, bool $placeAgreement = true): Document
    {
        Assert::assertSame($class->course_id, $course->id);
        $agreement = DB::transaction(function () use ($course, $placeAgreement): Document {
            $course->forceFill(['agreements_asked' => $placeAgreement])->save();
            $made = $this->app->make(TestAgreements::class)->create('Laser safety rules', 'Never leave the laser cutter while it runs.', false, null);
            Assert::assertNull($this->app->make(AttachedDocuments::class)->setOnCourse($course, [$made]));

            return $made;
        });
        Assert::assertInstanceOf(Document::class, $agreement);

        return $agreement;
    }

    /**
     * Record a document's current version signed by a person, or by their guardian for them.
     *
     * @param  Document  $document  The document that must be signed.
     * @param  Person  $person  Whom it is for.
     * @param  ?Person  $guardian  The guardian who signs; null for the person.
     */
    protected function signDocument(Document $document, Person $person, ?Person $guardian = null): void
    {
        $version = $this->app->make(TestAgreements::class)->currentVersions([$document])[$document->id];
        $signed = DB::transaction(fn (): object => $this->app->make(AgreementRepository::class)->recordSignature(new RecordSignatureRequest($version, $person, $person->display_name, AgreementSigningPlace::Portal, $guardian)));
        Assert::assertNotInstanceOf(Refusal::class, $signed);
    }
}
