<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\Agreements\AgreementRepository;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Documents\AttachedDocuments;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use Tests\Support\Agreements\TestAgreements;

/**
 * A class whose program asks an agreement to be signed (docs/design.md CNT-7): the program given one agreement
 * nobody has signed, past the operations; and a document signed for a person, or for
 * them by a guardian, as the portal records it.
 */
trait ProgramAgreementsAsked
{
    /**
     * Make a class's program carry one new agreement, the laser safety rules.
     *
     * @param  Session  $session  The class.
     * @param  Program  $program  Its program.
     * @return Document The agreement it carries.
     */
    protected function askProgramAgreement(Session $session, Program $program): Document
    {
        Assert::assertSame($session->program_id, $program->id);
        $agreement = DB::transaction(function () use ($program): Document {
            $made = $this->app->make(TestAgreements::class)->create('Laser safety rules', 'Never leave the laser cutter while it runs.', [], null);
            Assert::assertNull($this->app->make(AttachedDocuments::class)->setOnProgram($program, [$made]));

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
