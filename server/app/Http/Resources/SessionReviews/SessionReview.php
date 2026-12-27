<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionReviews;

use App\Enums\Catalogue\Permission;
use App\Enums\SessionReviews\SessionReviewState;
use App\Http\Resources\Reference;
use App\Http\Resources\SessionRequests\SessionSummary;
use App\Models\SessionReviews\SessionReview as SessionReviewRecord;
use App\Services\SessionReviews\SessionReviewPictures;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;
use App\Support\SessionReviews\SessionReviewSettings;

/**
 * A session review, as the API gives it (EVT-47): who wrote it, the session and its program, where it stands,
 * when it was asked, when it closes and when it was answered, its questions as they were asked with the
 * answers, whether the person lets the organization quote their words, and the pictures they added. It is
 * read by the person it is for, by the link that asks for it, and by an admin who views every review; an
 * instructor reads no review, only the summary of their program, which names nobody.
 */
#[Example(['id' => 'Bs5kD8tL', 'state' => 'answered', 'askedAt' => '2030-05-11T21:30:00Z', 'closesAt' => '2030-05-25T21:30:00Z', 'answeredAt' => '2030-05-12T10:15:00Z', 'quotable' => true, 'quoteAnsweredAt' => '2030-05-12T10:15:00Z'])]
final readonly class SessionReview implements ShownForRecord
{
    /**
     * @param  PublicId  $id  The review's id.
     * @param  ?Reference  $person  Who it is for: the person registered. Null for a caller who may not be given that person's name.
     * @param  SessionSummary  $session  The session, with its title and when it started.
     * @param  Reference  $program  The session's program.
     * @param  SessionReviewState  $state  Open, while it may be answered; answered; or closed, unanswered.
     * @param  \DateTimeInterface  $askedAt  When it was asked, as the session's attendance was handed in.
     * @param  \DateTimeInterface  $closesAt  When it closes, or closed: the organization's days a review stays open after it was asked.
     * @param  ?\DateTimeInterface  $answeredAt  When it was answered; null for one not answered.
     * @param  ?list<SessionReviewQuestion>  $questions  Its questions in their order, as they were asked, with the answers. Given by the read alone.
     * @param  ?bool  $quotable  Whether the person lets the organization quote their words on its website and in its publicity; null where they did not answer that.
     * @param  ?\DateTimeInterface  $quoteAnsweredAt  When they last answered that, or withdrew it; null where they did not answer it.
     * @param  ?list<SessionReviewPicture>  $pictures  The pictures the person took at the session and added to it, the newest first, at most five, each with when an admin approved it for the program's page; empty where it has none. Shown with the permission to see its pictures, which its own person and its link hold.
     */
    public function __construct(
        public PublicId $id,
        #[References('person')] public ?Reference $person,
        public SessionSummary $session,
        #[References('program')] public Reference $program,
        #[Derived] public SessionReviewState $state,
        public \DateTimeInterface $askedAt,
        public \DateTimeInterface $closesAt,
        public ?\DateTimeInterface $answeredAt,
        /** @var list<SessionReviewQuestion> Its questions in their order, as they were asked, with the answers. Given by the read alone. */
        #[ReadAlone] #[AtMost(SessionReviewSettings::MOST_QUESTIONS)] public ?array $questions,
        public ?bool $quotable,
        public ?\DateTimeInterface $quoteAnsweredAt,
        /** @var list<SessionReviewPicture> */
        #[ShownWith(Permission::EventsSessionReviewPictureView, Permission::EventsSessionReviewPictureMineView)] #[AtMost(SessionReviewPictures::MOST)] public ?array $pictures,
        private ?SessionReviewRecord $record = null,
    ) {}

    /** The review its pictures' permission is asked of: its own person and its link reach them through it. */
    #[\Override]
    public function shownFor(): ?SessionReviewRecord
    {
        return $this->record;
    }
}
