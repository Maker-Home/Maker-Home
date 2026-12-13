<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Certifications\NewlyCertified;
use App\Contracts\Courses\CourseFieldLists;
use App\Contracts\Courses\CourseStudents;
use App\Contracts\Events\CourseInstructorList;
use App\Contracts\Events\CourseRepository;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\People\RetiredProfileFieldUses;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\SearchGroup;
use App\Models\Courses\Course;
use App\Services\Audit\AuditRecordNames;
use App\Services\Courses\CourseActiveInstructorReferenceHolder;
use App\Services\Courses\CourseActiveInstructors;
use App\Services\Courses\CourseActiveInstructorsTable;
use App\Services\Courses\CourseCertifications;
use App\Services\Courses\CourseClassChanges;
use App\Services\Courses\CourseEditableFieldChecks;
use App\Services\Courses\CourseEditableFields;
use App\Services\Courses\CourseInstructorCheck;
use App\Services\Courses\CourseInstructorRecordResource;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\CourseListVisibility;
use App\Services\Courses\CoursePathResolver;
use App\Services\Courses\CoursePicturePathResolver;
use App\Services\Courses\CoursePictures;
use App\Services\Courses\CoursePicturesTable;
use App\Services\Courses\CourseRecordResource;
use App\Services\Courses\CourseResources;
use App\Services\Courses\Courses;
use App\Services\Courses\CoursesSearchSource;
use App\Services\Courses\CourseStudentSets;
use App\Services\Courses\CourseTaxClasses;
use App\Services\Courses\InstructorNeeds;
use App\Services\Courses\RosterScopeColumn;
use App\Services\Courses\RosterTypeColumn;
use App\Services\Files\StoredFiles;
use App\Support\Api\PathRecords;
use App\Support\Courses\CourseSettings;
use App\Support\Files\FilePurposes;
use App\Support\People\PersonReferenceHolders;
use App\Support\Search\SearchSources;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\ServiceProvider;

/**
 * The courses part (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): the reusable definitions of classes, with
 * their defaults and their lines for the age bands.
 *
 * It answers the courses to the other parts through {@see CourseRepository}, and who may teach each through
 * {@see CourseInstructorList}, whom their instructors see through {@see CourseStudents}, makes a person newly
 * certified to teach a course active for it ({@see NewlyCertified}), and resolves the path parameters
 * `courseId`, which names its record, with its answer for the check of a write's `If-Match`
 * ({@see CourseRecordResource}), and `coursePictureId`, its picture, whose purpose it declares
 * ({@see CoursePictures}). A merge of
 * two people moves who is active for each course. It declares how few active instructors a course may have
 * before it needs more (EVT-41), a whole number never under zero.
 */
final class CoursesServiceProvider extends ServiceProvider
{
    /**
     * Answer the courses, and who may teach each, to the other parts.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(CourseRepository::class, Courses::class);
        $this->app->singleton(CourseInstructorList::class, CourseInstructorCheck::class);
        $this->app->singleton(CourseActiveInstructorsTable::class);
        $this->app->singleton(NewlyCertified::class, CourseActiveInstructors::class);
        $this->app->singleton(RosterTypeColumn::class);
        $this->app->singleton(RosterScopeColumn::class);
        $this->app->singleton(CourseStudents::class, CourseStudentSets::class);
        $this->app->singleton(CoursePicturesTable::class);
        // Makes the file store only when a file is asked for, so a part that takes it as it is made never
        // makes the store early.
        $this->app->singleton(CoursePictures::class, static fn (Application $app): CoursePictures => new CoursePictures(
            static fn (): StoredFiles => $app->make(StoredFiles::class),
            $app->make(ConnectionResolverInterface::class),
            $app->make(CourseClassChanges::class),
            $app->make(CoursePicturesTable::class),
        ));
        $this->app->singleton(CourseEditableFields::class);
        $this->app->singleton(CourseFieldLists::class, CourseEditableFields::class);
        $this->app->singleton(RetiredProfileFieldUses::class, CourseEditableFields::class);
        $this->app->singleton(CourseActiveInstructorReferenceHolder::class);
        $this->app->singleton(CourseActiveInstructors::class);
        $this->app->singleton(CourseResources::class);
        $this->app->singleton(CourseCertifications::class);
        $this->app->singleton(CourseClassChanges::class);
        $this->app->singleton(CourseEditableFieldChecks::class);
        $this->app->singleton(CourseInstructorCheck::class);
        $this->app->singleton(CourseInstructors::class);
        $this->app->singleton(CourseListVisibility::class);
        $this->app->singleton(CoursePathResolver::class);
        $this->app->singleton(CoursePicturePathResolver::class);
        $this->app->singleton(CourseRecordResource::class);
        $this->app->singleton(CourseStudentSets::class);
        $this->app->singleton(CourseTaxClasses::class);
        $this->app->singleton(Courses::class);
        $this->app->singleton(CoursesSearchSource::class);
        $this->app->singleton(InstructorNeeds::class);
        $this->app->singleton(CourseInstructorRecordResource::class);
    }

    /**
     * Declare the part's setting with its check, the path parameters and the pictures' purpose, offer the
     * courses to search, and hold who is active for each course as references to people.
     */
    public function boot(): void
    {
        $this->app->make(AuditRecordNames::class)->add(Course::class);
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (CourseSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $this->app->make(SettingChecks::class)->add(CourseSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD, SettingChecks::atLeast(0));
        $this->app->make(PathRecords::class)->register(CourseRecordResource::PARAMETER, fn (): PathRecordResolver => $this->app->make(CoursePathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(CourseRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(CourseRecordResource::class));
        $this->app->make(PathRecords::class)->registerResource(CourseInstructorRecordResource::NAME, fn (): PathRecordResource => $this->app->make(CourseInstructorRecordResource::class));
        $this->app->make(PathRecords::class)->register('coursePictureId', fn (): PathRecordResolver => $this->app->make(CoursePicturePathResolver::class));
        $this->app->make(FilePurposes::class)->declare(CoursePictures::purpose());
        $this->app->make(SearchSources::class)->add(SearchGroup::Courses, fn (): SearchSource => $this->app->make(CoursesSearchSource::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(CourseActiveInstructorReferenceHolder::class));
    }
}
