<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\People\Minors;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Certifications\Certifications;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\CertificationDocuments;
use App\Services\Documents\DocumentRepository;
use App\Services\Programs\Programs;
use App\Support\ActedBy;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Documents\DocumentWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;
use Database\Fixtures\AgreementFixture;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The sample documents a certification and a program carry (docs/design.md CNT-7), made at the end of a load,
 * once the Shop steward holds their role ({@see IncludedSourceSamples}): the table saw's certification, the wood
 * shop's, carries its procedure, written by the Shop steward from the certification as a steward writes one, for
 * its holders; the woodshop's safety program carries a handout, for members, and two links after it, the table
 * saw's manual from its maker and a safety video; and the laser cutter's orientation
 * carries the laser safety rules, an agreement its classes ask to be signed at registering and before check-in,
 * which the first adult registered for one of them has signed and the second has not. Each is made where its
 * record carries none, so a second load makes nothing.
 */
final readonly class AttachedDocumentSamples
{
    /** The sample certification that carries a procedure, by its name in the set's words. */
    private const string CERTIFICATION = 'Table saw';

    /** The sample program that carries a handout, by its key in the set's words: the woodshop's safety class. */
    private const string PROGRAM = 'woodshopSafety';

    /** The procedure: its title and its body. */
    private const array PROCEDURE = ['Table saw procedure', "# Before you start\n\n- Check that the blade guard and the riving knife are on.\n- Set the blade a little above the stock.\n\n# While you cut\n\n- Stand to the side of the blade.\n- Use a push stick for every cut narrower than a hand.\n"];

    /** The sample program that carries an agreement to sign, by its key in the set's words: the laser cutter's orientation. */
    private const string AGREEMENT_PROGRAM = 'laserOrientation';

    /** The agreement the program asks to be signed: its title and its body. */
    private const array AGREEMENT = ['Laser safety rules', "I will never leave the laser cutter while it runs, keep the lid closed, cut only the materials on the approved list, and keep the fire extinguisher clear.\n"];

    /** The handout: its title and its body. */
    private const array HANDOUT = ['Woodshop safety handout', "# What we cover\n\n- The guards of each machine and what each one does.\n- Where to stand, and how to stop a machine.\n\nBring closed shoes and safety glasses.\n"];

    /** The links the woodshop's safety program carries after its handout: each title and web address. */
    private const array LINKS = [
        ['Table saw owner\'s manual', 'https://manuals.example.com/table-saw/owners-manual.pdf'],
        ['Woodshop safety video', 'https://video.example.com/watch/woodshop-safety'],
    ];

    /**
     * @param  CertificationDocuments  $fromCertification  Makes a document from a certification, as its steward does.
     * @param  DocumentRepository  $documents  Makes the handout.
     * @param  AttachedDocuments  $attached  What each record carries already, and the program's list.
     * @param  Certifications  $certifications  The certification, by its name.
     * @param  Programs  $programs  The program that carries the handout.
     * @param  AgreementFixture  $agreementFixture  Makes the agreement the laser program asks.
     * @param  AgreementDocuments  $agreementRepository  The version it stands at.
     * @param  AgreementRepository  $agreements  Records the one registrant's signature.
     * @param  Minors  $minors  Whether a registrant is under 18, whose own signature alone does not count.
     * @param  ConnectionResolverInterface  $connections  The transaction the signature is recorded in. Its default connection is asked at each call.
     */
    public function __construct(
        private CertificationDocuments $fromCertification,
        private DocumentRepository $documents,
        private AttachedDocuments $attached,
        private Certifications $certifications,
        private Programs $programs,
        private AgreementFixture $agreementFixture,
        private AgreementDocuments $agreementRepository,
        private AgreementRepository $agreements,
        private Minors $minors,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Make the procedure, and the handout with its links, each where its record carries none.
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
        $details = $context->programs[self::PROGRAM] ?? null;
        $program = $details === null ? null : $this->programs->record($details->id);
        if ($program !== null && ($this->attached->ofPrograms([$program->id])[$program->id] ?? []) === []) {
            // Members read it, until a document can be for the people registered for the program.
            $handout = self::accepted($this->documents->create(new DocumentWriting(...self::HANDOUT), new PeopleSetChoice(PeopleSetKey::GoodStanding), false, ActedBy::person($context->admin())));
            $carried = [$handout];
            foreach (self::LINKS as [$title, $address]) {
                $carried[] = self::accepted($this->documents->create(DocumentWriting::link($title, $address), new PeopleSetChoice(PeopleSetKey::GoodStanding), false, ActedBy::person($context->admin())));
            }
            self::accepted($this->attached->setOnProgram($program, $carried) ?? $handout);
            $made += count($carried);
        }

        return $made + $this->agreementMade($context);
    }

    /**
     * Make the agreement the laser program asks, where the program carries none, and sign it for the first adult
     * registered for a session of it, leaving the second to sign.
     *
     * @param  SampleContext  $context  The load.
     * @return int How many records were made: the agreement and the signature.
     */
    private function agreementMade(SampleContext $context): int
    {
        $details = $context->programs[self::AGREEMENT_PROGRAM] ?? null;
        $program = $details === null ? null : $this->programs->record($details->id);
        if ($program === null || ($this->attached->ofPrograms([$program->id])[$program->id] ?? []) !== []) {
            return 0;
        }
        $agreement = $this->agreementFixture->make(self::AGREEMENT[0], self::AGREEMENT[1], by: $context->admin());
        self::accepted($this->attached->setOnProgram($program, [$agreement]) ?? $agreement);
        $version = $this->agreementRepository->currentVersions([$agreement])[$agreement->id];
        $registered = (new Registration)->newQuery()->whereIn('session_id', (new Session)->newQuery()->where('program_id', $program->id)->select('id'))->whereNull('canceled_at')->orderBy('id')->pluck('person_id')->all();
        $adults = array_values(array_filter((new Person)->newQuery()->whereKey(array_values(array_unique($registered)))->orderBy('id')->get()->all(), fn (Person $person): bool => ! $this->minors->isUnder18($person)));
        if ($adults === []) {
            return 1;
        }
        $first = $adults[0];
        $signed = $this->connections->connection()->transaction(fn (): AgreementSignature|Refusal => $this->agreements->recordSignature(new RecordSignatureRequest($version, $first, $first->display_name, AgreementSigningPlace::Portal)));
        if ($signed instanceof Refusal) {
            throw new \LogicException('The sample signature was refused: '.$signed->message);
        }

        return 2;
    }

    /**
     * An answer that is no refusal.
     *
     * @param  Document|Refusal  $result  The answer.
     *
     * @throws \LogicException When it is a refusal, which a sample never is.
     */
    private static function accepted(Document|Refusal $result): Document
    {
        return $result instanceof Refusal ? throw new \LogicException('A sample document was refused: '.$result->message) : $result;
    }
}
