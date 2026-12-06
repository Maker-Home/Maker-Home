<?php

declare(strict_types=1);

namespace App\Http\Resources\ClassReviews;

use App\Enums\ClassReviews\ClassReviewState;
use App\Http\Resources\ClassRequests\ClassSummary;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A class review, as the API gives it (docs/design.md EVT-47): who wrote it, the class and its course, where
 * it stands, when it was asked, when it closes and when it was answered, its questions as they were asked
 * with the answers, and whether the person lets the organization quote their words. It is read by the person
 * it is for, by the link that asks for it, and by an admin who views every review; an instructor reads no
 * review, only the summary of their course, which names nobody.
 */
final readonly class ClassReview
{
    /**
     * @param  PublicId  $id  The review's id.
     * @param  ?Reference  $person  Who it is for: the person registered. Null for a caller who may not be given that person's name.
     * @param  ClassSummary  $event  The class, with its title and when its first meeting started.
     * @param  Reference  $course  The class's course.
     * @param  ClassReviewState  $state  Open, while it may be answered; answered; or closed, unanswered.
     * @param  \DateTimeInterface  $askedAt  When it was asked, as the class's attendance was handed in.
     * @param  \DateTimeInterface  $closesAt  When it closes, or closed: the organization's days a review stays open after it was asked.
     * @param  ?\DateTimeInterface  $answeredAt  When it was answered; null for one not answered.
     * @param  ?list<ClassReviewQuestion>  $questions  Its questions in their order, as they were asked, with the answers. Given by the read alone.
     * @param  ?bool  $quotable  Whether the person lets the organization quote their words on its website and in its publicity; null where they did not answer that.
     * @param  ?\DateTimeInterface  $quoteAnsweredAt  When they last answered that, or withdrew it; null where they did not answer it.
     */
    public function __construct(
        public PublicId $id,
        #[References('person')] public ?Reference $person,
        public ClassSummary $event,
        #[References('course')] public Reference $course,
        #[Derived] public ClassReviewState $state,
        public \DateTimeInterface $askedAt,
        public \DateTimeInterface $closesAt,
        public ?\DateTimeInterface $answeredAt,
        /** @var list<ClassReviewQuestion> Its questions in their order, as they were asked, with the answers. Given by the read alone. */
        #[ReadAlone] public ?array $questions,
        public ?bool $quotable,
        public ?\DateTimeInterface $quoteAnsweredAt,
    ) {}
}
