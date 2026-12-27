<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Enums\SessionReviews\SessionReviewSummaryInclude;
use App\Enums\SettingGroup;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Controllers\Api\SessionReviews\ReadSessionReview;
use App\Http\Controllers\Api\SessionReviews\ReadSessionReviewPicture;
use App\Http\Resources\SessionReviews\SessionReviewPicture as SessionReviewPictureResource;
use App\Listeners\SessionReviews\AskForSessionReviews;
use App\Models\SessionReviews\SessionReview;
use App\Models\SessionReviews\SessionReviewPicture;
use App\Models\SessionReviews\SessionReviewQuestion;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\SessionReviews\RegistrationSessionReviews;
use App\Services\SessionReviews\ReviewAskedReceivers;
use App\Services\SessionReviews\ReviewedSessionsInclude;
use App\Services\SessionReviews\SessionReviewLinks;
use App\Services\SessionReviews\SessionReviewNotices;
use App\Services\SessionReviews\SessionReviewPathResolver;
use App\Services\SessionReviews\SessionReviewPicturePathResolver;
use App\Services\SessionReviews\SessionReviewPictures;
use App\Services\SessionReviews\SessionReviewReader;
use App\Services\SessionReviews\SessionReviewRecordResource;
use App\Services\SessionReviews\SessionReviewResources;
use App\Services\SessionReviews\SessionReviews;
use App\Services\SessionReviews\SessionReviewStatus;
use App\Services\SessionReviews\SessionReviewStillOpen;
use App\Services\SessionReviews\SessionReviewSummaries;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Files\FilePurposes;
use App\Support\Hooks\HookListeners;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationSequences;
use App\Support\SessionReviews\SessionReviewSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\Stubs\SinglePurposeLinkTypes;
use Illuminate\Support\ServiceProvider;

/**
 * Session reviews (EVT-47): one person's answers about one class they came to, asked once its
 * attendance is handed in, where its program asks for reviews.
 *
 * A review's picture is answered for the check of an approval's `If-Match`. Its two reports of the
 * catalogue, Session reviews and Review comments, are the reports part's.
 */
final class SessionReviewsServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SessionReviewResources::class);
        $this->app->singleton(ReviewAskedReceivers::class);
        $this->app->singleton(SessionReviewLinks::class);
        $this->app->singleton(SessionReviewPathResolver::class);
        $this->app->singleton(SessionReviewPicturePathResolver::class);
        $this->app->singleton(SessionReviewPictures::class);
        $this->app->singleton(SessionReviewReader::class);
        $this->app->singleton(SessionReviewStatus::class);
        $this->app->singleton(SessionReviewStillOpen::class);
        $this->app->singleton(SessionReviewSummaries::class);
        $this->app->singleton(ReviewedSessionsInclude::class);
        $this->app->singleton(SessionReviews::class);
        $this->app->singleton(RegistrationSessionReviews::class);
        $this->app->singleton(SessionReviewRecordResource::class);
    }

    /**
     * Declare the settings with their checks, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        // The sessions of a program's reviews, an include of the read of what they say (API-25).
        $this->app->make(RecordIncludes::class)->add(SessionReviewSummaryInclude::Sessions, fn (): RecordInclude => $this->app->make(ReviewedSessionsInclude::class));
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A review is named by its session, never its person.
        $recordNames->addNamedBy(SessionReview::class, $recordNames->byReference(SessionReview::class, 'session_id'));
        $recordNames->addThroughParent(SessionReviewPicture::class, SessionReviewQuestion::class);
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (SessionReviewSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Programs);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(SessionReviewSettings::QUESTIONS, SessionReviewSettings::questionsProblem(...));
        $checks->add(SessionReviewSettings::OPEN_DAYS, SettingChecks::between(SessionReviewSettings::FEWEST_OPEN_DAYS, SessionReviewSettings::MOST_OPEN_DAYS));
        $checks->add(SessionReviewSettings::INSTRUCTOR_MINIMUM, SettingChecks::atLeast(1));

        $this->app->make(HookListeners::class)->listen(AskForSessionReviews::HOOK, AskForSessionReviews::class);

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (SessionReviewNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        foreach (SessionReviewNotices::sequences() as $sequence) {
            $this->app->make(NotificationSequences::class)->declare($sequence, SettingGroup::Programs);
        }

        $this->app->make(PathRecords::class)->register(SessionReviewRecordResource::PARAMETER, fn (): PathRecordResolver => $this->app->make(SessionReviewPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(SessionReviewRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(SessionReviewRecordResource::class));
        $this->app->make(PathRecords::class)->register(SessionReviewPicturePathResolver::PARAMETER, fn (): PathRecordResolver => $this->app->make(SessionReviewPicturePathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(SessionReviewPicturePathResolver::PARAMETER, fn (): PathRecordResource => new LockedRowResource(
            $this->app->make(ReadPermission::class), SessionReviewPicturePathResolver::PARAMETER, SessionReviewPicture::class, ReadSessionReviewPicture::class,
            fn (SessionReviewPicture $picture): SessionReviewPictureResource => $this->app->make(SessionReviewResources::class)->pictureOf($picture),
            ReadSessionReview::class,
        ));
        $this->app->make(FilePurposes::class)->declare(SessionReviewPictures::purpose());
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::SessionReview, fn (string $id): ?LinkSubject => $this->app->make(SessionReviewLinks::class)->subject($id));
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::SessionReview, fn (string $id): bool => $this->app->make(SessionReviewLinks::class)->stands($id));
    }
}
