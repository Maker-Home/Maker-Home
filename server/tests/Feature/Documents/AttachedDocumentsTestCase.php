<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Contracts\Certifications\CertificationRepository;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Programs\Program;
use App\Services\Certifications\Certifications;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\DocumentRepository;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\Documents\DocumentWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\ProgramFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Certifications\CarriedPermissions;

/**
 * The base of the tests of the documents a program and a certification carry (docs/design.md CNT-7, PRM-5), on
 * the base of the tests of documents that must be signed, the clock stopped: areas and certifications managed from
 * them, a program that grants one, the stewards of each type, and documents tied to certifications and programs past
 * the operations, so each test sets up only what it asks.
 */
abstract class AttachedDocumentsTestCase extends SignedDocumentsTestCase
{
    use CarriedPermissions;

    /** How many days a sample certification lasts. */
    protected const int VALIDITY_DAYS = 365;

    /** How many days before it ends renewal opens. */
    protected const int RENEWAL_OPENS_DAYS = 30;

    /** How many days after it ends it can still be renewed. */
    protected const int RENEWABLE_DAYS = 60;

    /** What a steward of certifications holds: the permission to manage them, and to write their documents. */
    protected const array STEWARD = [Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate];

    /**
     * A new area, at the top.
     */
    protected function newArea(): Area
    {
        $details = $this->app->make(AreaFixture::class)->area('Shop');

        return $this->stored(Area::class)->whereKey($details->key)->sole();
    }

    /**
     * A certification managed from an area, or from none, granted by a program where one is given.
     *
     * @param  ?Area  $area  The area it is managed from.
     * @param  ?Program  $program  The program that grants it.
     * @param  string  $stem  The start of its name, which ends in an id of its own.
     */
    protected function certificationIn(?Area $area, ?Program $program = null, string $stem = 'Certification'): Certification
    {
        return DB::transaction(fn (): Certification => $this->app->make(Certifications::class)->create(new CertificationDetails(
            $stem.' '.$this->ids->next()->value,
            '',
            $area,
            self::VALIDITY_DAYS,
            self::RENEWAL_OPENS_DAYS,
            self::RENEWABLE_DAYS,
            [RenewalMethod::Grant],
            $program,
            null,
        )));
    }

    /**
     * A program made through the programs part's fixture.
     *
     * @param  string  $stem  The start of its name, which ends in a tail of its own.
     */
    protected function program(string $stem = 'Safety class one'): Program
    {
        return $this->app->make(ProgramFixture::class)->forMembers(stem: $stem);
    }

    /**
     * A person with a second factor holding the permission to manage certifications through a role limited to
     * one record, signed in: an area's steward.
     *
     * @param  HoldingLimitType  $type  The type of record.
     * @param  string  $recordId  The record's public id.
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function stewardOf(HoldingLimitType $type, string $recordId): array
    {
        $person = $this->withFactor();
        $this->grantWithin($person, self::STEWARD, new GrantLimit($type, $recordId));

        return [$person, $this->callers->signedIn($person)['headers']];
    }

    /**
     * A person with a second factor who was to be a program's steward, signed in: the role that manages
     * certifications is refused them limited to a program, since those permissions may be limited to an area
     * alone (PRM-5), so the person holds nothing.
     *
     * @param  string  $programId  The program's public id.
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function refusedStewardOfProgram(string $programId): array
    {
        $person = $this->withFactor();
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Program steward '.bin2hex(random_bytes(6)), self::STEWARD));
        $refused = $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system(), new GrantLimit(HoldingLimitType::Program, $programId));
        $this->assertInstanceOf(Refusal::class, $refused, 'Managing certifications is not limited to a program.');
        $this->assertSame(RefusalCode::LimitNotAllowed, $refused->code);
        $this->assertSame(0, $this->stored(RoleGrant::class)->where('person_id', $person->id)->count());

        return [$person, $this->callers->signedIn($person)['headers']];
    }

    /**
     * A person with a second factor who holds, for a program, the certification its instructors hold, which
     * carries the permission to manage certifications within its program, signed in.
     *
     * @param  Program  $program  The program, which is given that certification for its instructors.
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function carriedWithin(Program $program): array
    {
        $instructors = $this->carry($this->certificationIn(null), [Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate], PermissionsWithin::Program);
        DB::transaction(static function () use ($program, $instructors): void {
            $program->instructor_certification_id = $instructors->id;
            $program->save();
        });
        $person = $this->withFactor();
        $this->grantNow($person, $instructors);

        return [$person, $this->callers->signedIn($person)['headers']];
    }

    /**
     * Grant a person a certification by hand, now, as the certifications part grants it to another part.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    protected function grantNow(Person $person, Certification $certification): void
    {
        $grants = $this->app->make(CertificationRepository::class);
        $this->assertTrue(DB::transaction(fn (): mixed => $grants->grant(null, $person, $grants->findForUpdate($certification->id) ?? $certification)));
    }

    /**
     * A document a steward would write: need not be signed, not in the menu, for a certification's holders or as
     * given, made by the system.
     *
     * @param  ?PeopleSetChoice  $audience  Who may read it; null for everyone.
     * @param  bool  $inMenu  Whether it is listed in the menu.
     * @param  ?string  $title  Its title; null for one of its own.
     */
    protected function procedure(?PeopleSetChoice $audience = null, bool $inMenu = false, ?string $title = null): Document
    {
        $made = $this->app->make(DocumentRepository::class)->create(new DocumentWriting($title ?? 'Procedure '.$this->ids->next()->value, "Check the guard.\n"), $audience, $inMenu, ActedBy::system());
        $this->assertInstanceOf(Document::class, $made);

        return $made;
    }

    /**
     * The holders of a certification, as an audience.
     *
     * @param  Certification  $certification  The certification.
     */
    protected static function holdersOf(Certification $certification): PeopleSetChoice
    {
        return new PeopleSetChoice(PeopleSetKey::CertificationHolders, $certification->public_id);
    }

    /**
     * Set a certification's documents whole, past the operations.
     *
     * @param  Certification  $certification  The certification.
     * @param  list<Document>  $documents  Its documents, in order.
     */
    protected function carriedBy(Certification $certification, array $documents): void
    {
        $this->assertNull(DB::transaction(fn (): mixed => $this->app->make(AttachedDocuments::class)->setOnCertification($certification, $documents)));
    }

    /**
     * Set a program's documents whole, past the operations.
     *
     * @param  Program  $program  The program.
     * @param  list<Document>  $documents  Its documents, in order.
     */
    protected function carriedByProgram(Program $program, array $documents): void
    {
        $this->assertNull(DB::transaction(fn (): mixed => $this->app->make(AttachedDocuments::class)->setOnProgram($program, $documents)));
    }
}
