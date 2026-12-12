<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Controllers\Api\ClassReviews\ReadClassReviewPicture;
use App\Http\Resources\ClassReviews\ClassReviewPicture as ClassReviewPictureResource;
use App\Listeners\ClassReviews\AskForClassReviews;
use App\Models\ClassReviews\ClassReviewPicture;
use App\Services\ClassReviews\ClassReviewAskedReceivers;
use App\Services\ClassReviews\ClassReviewLinks;
use App\Services\ClassReviews\ClassReviewNotices;
use App\Services\ClassReviews\ClassReviewPathResolver;
use App\Services\ClassReviews\ClassReviewPicturePathResolver;
use App\Services\ClassReviews\ClassReviewPictures;
use App\Services\ClassReviews\ClassReviewReader;
use App\Services\ClassReviews\ClassReviewRecordResource;
use App\Services\ClassReviews\ClassReviewResources;
use App\Services\ClassReviews\ClassReviews;
use App\Services\ClassReviews\ClassReviewStatus;
use App\Services\ClassReviews\ClassReviewStillOpen;
use App\Services\ClassReviews\ClassReviewSummaries;
use App\Services\ClassReviews\RegistrationClassReviews;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\ClassReviews\ClassReviewSettings;
use App\Support\Files\FilePurposes;
use App\Support\Hooks\HookListeners;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationSequences;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\Stubs\SinglePurposeLinkTypes;
use Illuminate\Support\ServiceProvider;

/**
 * Class reviews (docs/design.md EVT-47): one person's answers about one class they came to, asked once its
 * attendance is handed in, where its course asks for reviews.
 *
 * It declares and checks the part's settings, listens on `event.attendanceSubmitted` to ask for the reviews,
 * declares the notice that asks for one and its sequence, resolves the path parameter `classReviewId` and
 * answers it for the check of a write's `If-Match`, resolves `classReviewPictureId` and answers it for the check of an approval's `If-Match`, declares the purpose a
 * review's pictures are kept under, and answers for the link that answers a review. Its two
 * reports of the catalogue, Class reviews and Review comments, are the reports part's.
 */
final class ClassReviewsServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ClassReviewResources::class);
        $this->app->singleton(ClassReviewAskedReceivers::class);
        $this->app->singleton(ClassReviewLinks::class);
        $this->app->singleton(ClassReviewPathResolver::class);
        $this->app->singleton(ClassReviewPicturePathResolver::class);
        $this->app->singleton(ClassReviewPictures::class);
        $this->app->singleton(ClassReviewReader::class);
        $this->app->singleton(ClassReviewStatus::class);
        $this->app->singleton(ClassReviewStillOpen::class);
        $this->app->singleton(ClassReviewSummaries::class);
        $this->app->singleton(ClassReviews::class);
        $this->app->singleton(RegistrationClassReviews::class);
        $this->app->singleton(ClassReviewRecordResource::class);
    }

    /**
     * Declare the part's settings, listener, notice, path parameters, link and the purpose its pictures are kept under.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (ClassReviewSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(ClassReviewSettings::QUESTIONS, ClassReviewSettings::questionsProblem(...));
        $checks->add(ClassReviewSettings::OPEN_DAYS, SettingChecks::between(ClassReviewSettings::FEWEST_OPEN_DAYS, ClassReviewSettings::MOST_OPEN_DAYS));
        $checks->add(ClassReviewSettings::INSTRUCTOR_MINIMUM, SettingChecks::atLeast(1));

        $this->app->make(HookListeners::class)->listen(AskForClassReviews::HOOK, AskForClassReviews::class);

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ClassReviewNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        foreach (ClassReviewNotices::sequences() as $sequence) {
            $this->app->make(NotificationSequences::class)->declare($sequence);
        }

        $this->app->make(PathRecords::class)->register(ClassReviewRecordResource::PARAMETER, fn (): PathRecordResolver => $this->app->make(ClassReviewPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(ClassReviewRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(ClassReviewRecordResource::class));
        $this->app->make(PathRecords::class)->register(ClassReviewPicturePathResolver::PARAMETER, fn (): PathRecordResolver => $this->app->make(ClassReviewPicturePathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(ClassReviewPicturePathResolver::PARAMETER, fn (): PathRecordResource => new LockedRowResource(
            $this->app->make(ReadPermission::class), ClassReviewPicturePathResolver::PARAMETER, ClassReviewPicture::class, ReadClassReviewPicture::class,
            fn (ClassReviewPicture $picture): ClassReviewPictureResource => $this->app->make(ClassReviewResources::class)->pictureOf($picture),
        ));
        $this->app->make(FilePurposes::class)->declare(ClassReviewPictures::purpose());
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::ClassReview, fn (string $id): ?LinkSubject => $this->app->make(ClassReviewLinks::class)->subject($id));
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::ClassReview, fn (string $id): bool => $this->app->make(ClassReviewLinks::class)->stands($id));
    }
}
