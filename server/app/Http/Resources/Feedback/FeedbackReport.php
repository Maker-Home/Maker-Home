<?php

declare(strict_types=1);

namespace App\Http\Resources\Feedback;

use App\Enums\Feedback\FeedbackState;
use App\Enums\Feedback\FeedbackType;
use App\Http\Resources\Reference;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\Feedback\SentReport;
use App\Support\PublicId;

/**
 * A feedback report, as the API gives it (ADM-19): what a signed-in person sent about a page.
 *
 * Its sender, when it arrived and the release the server ran are the server's own facts.
 * Everything from `url` to `pages` is what the page said about itself, the page's claim, which is shown as
 * such and never the basis of a decision. Every text in it was written by the sender's page: a client shows
 * it as text and never as markup, and makes an address a link only where it is one of its own pages.
 */
#[Example(['id' => 'Bs5kD8tL', 'type' => 'bug', 'state' => 'new', 'message' => 'The Save button does nothing on the plan page.', 'receivedAt' => '2030-05-04T18:30:00Z', 'release' => '0f3a9c2b7d4e5f6071829a3b4c5d6e7f8a9b0c1d', 'url' => 'https://frontend.example.org/admin/plans/Bs5kD8tL', 'title' => 'Individual', 'referrer' => null, 'widgetVersion' => '1.4.0', 'openedAt' => '2030-05-04T18:28:00Z', 'sentAt' => '2030-05-04T18:30:00Z', 'pageRelease' => null, 'closedAt' => null])]
final readonly class FeedbackReport
{
    /**
     * @param  PublicId  $id  The report's id.
     * @param  FeedbackType  $type  What the person picked.
     * @param  FeedbackState  $state  New, or how it was closed. Worked out from how it was closed.
     * @param  string  $message  What the person typed.
     * @param  ?Reference  $sender  Who sent it, given to every caller who may read the report.
     * @param  \DateTimeInterface  $receivedAt  When it arrived.
     * @param  ?string  $release  The commit the server ran when it arrived; null where it could not be read.
     * @param  string  $url  The address of the page it was sent from.
     * @param  ?string  $title  The page's title; null where none was given.
     * @param  ?string  $referrer  The page before; null where none was given.
     * @param  string  $widgetVersion  The version of the Feedback widget that sent it.
     * @param  \DateTimeInterface  $openedAt  When the panel was opened, by the browser's clock.
     * @param  \DateTimeInterface  $sentAt  When Send was pressed, by the browser's clock.
     * @param  ?string  $pageRelease  The release the page said it was; null where it said none.
     * @param  ?FeedbackClient  $client  The browser; null where the page said nothing of it.
     * @param  list<FeedbackError>  $errors  The errors the page had, oldest first.
     * @param  list<FeedbackNetworkRequest>  $requests  The requests the page made, oldest first.
     * @param  list<FeedbackPage>  $pages  The pages a recording went through, oldest first; empty where it went through one.
     * @param  ?FeedbackFile  $screenshot  Its screenshot; null where none was sent, or it was deleted some time after the report was closed.
     * @param  ?FeedbackFile  $video  Its screen recording; null where none was sent, or it was deleted some time after the report was closed.
     * @param  ?\DateTimeInterface  $closedAt  When it was closed; null while it is new.
     */
    public function __construct(
        public PublicId $id,
        public FeedbackType $type,
        public FeedbackState $state,
        public string $message,
        #[MayBeLeftOut] #[References('person')] public ?Reference $sender,
        public \DateTimeInterface $receivedAt,
        public ?string $release,
        public string $url,
        public ?string $title,
        public ?string $referrer,
        public string $widgetVersion,
        public \DateTimeInterface $openedAt,
        public \DateTimeInterface $sentAt,
        public ?string $pageRelease,
        public ?FeedbackClient $client,
        #[AtMost(SentReport::ERRORS_MAX)] public array $errors,
        #[AtMost(SentReport::REQUESTS_MAX)] public array $requests,
        #[AtMost(SentReport::PAGES_MAX)] public array $pages,
        public ?FeedbackFile $screenshot,
        public ?FeedbackFile $video,
        public ?\DateTimeInterface $closedAt,
    ) {}
}
