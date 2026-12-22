<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Certifications\NewlyCertified;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\People\RetiredProfileFieldUses;
use App\Contracts\Programs\ProgramFieldLists;
use App\Contracts\Programs\ProgramStudents;
use App\Contracts\Search\SearchSource;
use App\Contracts\Sessions\ProgramInstructorList;
use App\Contracts\Sessions\ProgramRepository;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\SettingGroup;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramAccessArea;
use App\Models\Programs\ProgramAccessTool;
use App\Models\Programs\ProgramActiveInstructor;
use App\Models\Programs\ProgramAgeLine;
use App\Models\Programs\ProgramCategory;
use App\Models\Programs\ProgramDocument;
use App\Models\Programs\ProgramEditableField;
use App\Models\Programs\ProgramLink;
use App\Models\Programs\ProgramPicture;
use App\Models\Programs\ProgramRequiredCertification;
use App\Services\Audit\AuditRecordNames;
use App\Services\Files\StoredFiles;
use App\Services\Programs\InstructorNeeds;
use App\Services\Programs\ProgramActiveInstructorReferenceHolder;
use App\Services\Programs\ProgramActiveInstructors;
use App\Services\Programs\ProgramActiveInstructorsTable;
use App\Services\Programs\ProgramCertifications;
use App\Services\Programs\ProgramEditableFieldChecks;
use App\Services\Programs\ProgramEditableFields;
use App\Services\Programs\ProgramInstructorCheck;
use App\Services\Programs\ProgramInstructorRecordResource;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\ProgramLinks;
use App\Services\Programs\ProgramListVisibility;
use App\Services\Programs\ProgramPathResolver;
use App\Services\Programs\ProgramPicturePathResolver;
use App\Services\Programs\ProgramPictures;
use App\Services\Programs\ProgramPicturesTable;
use App\Services\Programs\ProgramRecordResource;
use App\Services\Programs\ProgramResources;
use App\Services\Programs\Programs;
use App\Services\Programs\ProgramSessionChanges;
use App\Services\Programs\ProgramsSearchSource;
use App\Services\Programs\ProgramStudentSets;
use App\Services\Programs\ProgramTaxClasses;
use App\Services\Programs\RosterScopeColumn;
use App\Services\Programs\RosterTypeColumn;
use App\Support\Api\PathRecords;
use App\Support\Files\FilePurposes;
use App\Support\People\PersonReferenceHolders;
use App\Support\Programs\ProgramSettings;
use App\Support\Search\SearchSources;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\ServiceProvider;

/**
 * The programs part (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): the reusable definitions of classes, with
 * their defaults and their lines for the age bands.
 *
 * It answers the programs to the other parts through {@see ProgramRepository}, and who may teach each through
 * {@see ProgramInstructorList}, whom their instructors see through {@see ProgramStudents}, makes a person newly
 * certified to teach a program active for it ({@see NewlyCertified}), and resolves the path parameters
 * `programId`, which names its record, with its answer for the check of a write's `If-Match`
 * ({@see ProgramRecordResource}), and `programPictureId`, its picture, whose purpose it declares
 * ({@see ProgramPictures}). A merge of
 * two people moves who is active for each program. It declares how few active instructors a program may have
 * before it needs more (EVT-41), a whole number never under zero.
 */
final class ProgramsServiceProvider extends ServiceProvider
{
    /**
     * Answer the programs, and who may teach each, to the other parts.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ProgramRepository::class, Programs::class);
        $this->app->singleton(ProgramInstructorList::class, ProgramInstructorCheck::class);
        $this->app->singleton(ProgramActiveInstructorsTable::class);
        $this->app->singleton(NewlyCertified::class, ProgramActiveInstructors::class);
        $this->app->singleton(RosterTypeColumn::class);
        $this->app->singleton(RosterScopeColumn::class);
        $this->app->singleton(ProgramStudents::class, ProgramStudentSets::class);
        $this->app->singleton(ProgramPicturesTable::class);
        // Makes the file store only when a file is asked for, so a part that takes it as it is made never
        // makes the store early.
        $this->app->singleton(ProgramPictures::class, static fn (Application $app): ProgramPictures => new ProgramPictures(
            static fn (): StoredFiles => $app->make(StoredFiles::class),
            $app->make(ConnectionResolverInterface::class),
            $app->make(ProgramSessionChanges::class),
            $app->make(ProgramPicturesTable::class),
        ));
        $this->app->singleton(ProgramEditableFields::class);
        $this->app->singleton(ProgramFieldLists::class, ProgramEditableFields::class);
        $this->app->singleton(RetiredProfileFieldUses::class, ProgramEditableFields::class);
        $this->app->singleton(ProgramActiveInstructorReferenceHolder::class);
        $this->app->singleton(ProgramActiveInstructors::class);
        $this->app->singleton(ProgramLinks::class);
        $this->app->singleton(ProgramResources::class);
        $this->app->singleton(ProgramCertifications::class);
        $this->app->singleton(ProgramSessionChanges::class);
        $this->app->singleton(ProgramEditableFieldChecks::class);
        $this->app->singleton(ProgramInstructorCheck::class);
        $this->app->singleton(ProgramInstructors::class);
        $this->app->singleton(ProgramListVisibility::class);
        $this->app->singleton(ProgramPathResolver::class);
        $this->app->singleton(ProgramPicturePathResolver::class);
        $this->app->singleton(ProgramRecordResource::class);
        $this->app->singleton(ProgramStudentSets::class);
        $this->app->singleton(ProgramTaxClasses::class);
        $this->app->singleton(Programs::class);
        $this->app->singleton(ProgramsSearchSource::class);
        $this->app->singleton(InstructorNeeds::class);
        $this->app->singleton(ProgramInstructorRecordResource::class);
    }

    /**
     * Declare the part's setting with its check, the path parameters and the pictures' purpose, offer the
     * programs to search, and hold who is active for each program as references to people.
     */
    public function boot(): void
    {
        $this->app->make(AuditRecordNames::class)->add(Program::class, ProgramLink::class);
        $this->app->make(AuditRecordNames::class)->addThroughParent(ProgramAccessArea::class, ProgramAccessTool::class, ProgramActiveInstructor::class, ProgramAgeLine::class, ProgramCategory::class, ProgramDocument::class, ProgramEditableField::class, ProgramPicture::class, ProgramRequiredCertification::class);
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (ProgramSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Programs);
        }
        $this->app->make(SettingChecks::class)->add(ProgramSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD, SettingChecks::atLeast(0));
        $this->app->make(PathRecords::class)->register(ProgramRecordResource::PARAMETER, fn (): PathRecordResolver => $this->app->make(ProgramPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(ProgramRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(ProgramRecordResource::class));
        $this->app->make(PathRecords::class)->registerResource(ProgramInstructorRecordResource::NAME, fn (): PathRecordResource => $this->app->make(ProgramInstructorRecordResource::class));
        $this->app->make(PathRecords::class)->register('programPictureId', fn (): PathRecordResolver => $this->app->make(ProgramPicturePathResolver::class));
        $this->app->make(FilePurposes::class)->declare(ProgramPictures::purpose());
        $this->app->make(SearchSources::class)->add(SearchGroup::Programs, fn (): SearchSource => $this->app->make(ProgramsSearchSource::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ProgramActiveInstructorReferenceHolder::class));
    }
}
