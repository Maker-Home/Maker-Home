<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordAnswer;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\QueueKey;
use App\Http\Controllers\Api\TeachingOffers\ListPersonTeachingOffers;
use App\Http\Resources\TeachingOffers\TeachingOffer as TeachingOfferAnswer;
use App\Jobs\TeachingOffers\AnnounceTeacherNeeded;
use App\Models\TeachingOffers\TeachingOffer;
use App\Services\TeachingOffers\NeedsTeacherQueue;
use App\Services\TeachingOffers\TeacherNeededWarning;
use App\Services\TeachingOffers\TeachingOfferAnswers;
use App\Services\TeachingOffers\TeachingOfferNotices;
use App\Services\TeachingOffers\TeachingOfferPathResolver;
use App\Services\TeachingOffers\TeachingOfferReader;
use App\Services\TeachingOffers\TeachingOfferReferenceHolder;
use App\Services\TeachingOffers\TeachingOffersQueue;
use App\Services\TeachingOffers\TeachingOfferTables;
use App\Support\Api\LockedRowAnswer;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\RecordNames;
use App\Support\People\PersonReferenceHolders;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\TeachingOffers\TeachingOfferSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Offers to teach (docs/design.md EVT-18, W-51): a course that people want and that has no class coming,
 * and a class that is coming with no instructor, need a teacher; the course's instructors are told, one
 * offers, and an admin who manages events accepts or declines.
 *
 * It keeps one answer of whether the offers' table is there yet, resolves the path parameter
 * `teachingOfferId`, registers its holder of references to people for a merge, names an offer in a notice
 * to a role by its course, declares the setting of the warning days with its check, the events role's
 * queues of what needs a teacher and of offers to teach, the six notices, and the hourly job that
 * announces what needs a teacher.
 */
final class TeachingOffersServiceProvider extends ServiceProvider
{
    /**
     * Keep one answer of whether the table is there.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(TeachingOfferTables::class);
    }

    /**
     * Declare the part's path parameter with its record's answer, holder, names, setting, queues, notices and job.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('teachingOfferId', fn (): PathRecordResolver => $this->app->make(TeachingOfferPathResolver::class));
        $this->app->make(PathRecords::class)->registerAnswer('teachingOfferId', fn (): PathRecordAnswer => new LockedRowAnswer($this->app->make(ReadPermission::class), 'teachingOfferId', TeachingOffer::class, ListPersonTeachingOffers::class, fn (TeachingOffer $offer): TeachingOfferAnswer => $this->app->make(TeachingOfferAnswers::class)->of([$offer])[0]));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(TeachingOfferReferenceHolder::class));
        $this->app->make(RecordNames::class)->add('teachingOfferId', fn (string $id): ?string => $this->app->make(TeachingOfferReader::class)->courseNameOf($id));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (TeachingOfferSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $this->app->make(SettingChecks::class)->add(TeachingOfferSettings::WARNING_DAYS, SettingChecks::atLeast(1));
        $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::NeedsTeacher, 'Needs a teacher', [QueueKey::NeedsTeacher->startingRole()], fn (): QueueReader => $this->app->make(NeedsTeacherQueue::class)));
        $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::TeachingOffers, 'Offers to teach', [QueueKey::TeachingOffers->startingRole()], fn (): QueueReader => $this->app->make(TeachingOffersQueue::class)));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([...TeachingOfferNotices::entries(), TeacherNeededWarning::entry()] as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(SchedulableJobs::class)->register(AnnounceTeacherNeeded::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(AnnounceTeacherNeeded::class)->name(AnnounceTeacherNeeded::key())->hourly();
        });
    }
}
