{{--
    A session review's answers, read back (App\Support\Portal\SessionReviewForm, EVT-47), on the person's page
    of their review in the portal once it is sent (portal.sessionReviews.show) and on the admin's page of a
    review (admin.sessionReviews.show): each of $review's questions, as it was asked, with its answer in
    words, "Not answered" for one left empty, and last the fixed question whether the words may be quoted.
--}}
@use('App\Support\Portal\SessionReviewForm')
<dl class="mb-0" data-testid="reviewAnswers">
    @foreach ($review->questions ?? [] as $question)
        <dt>{{ $question->text }}</dt>
        <dd class="mh-message-text" data-testid="reviewAnswer-{{ $question->key }}">{{ SessionReviewForm::answerWords($question) }}</dd>
    @endforeach
    <dt>{{ SessionReviewForm::QUOTE_QUESTION }}</dt>
    <dd class="mb-0" data-testid="reviewAnswerQuotable">{{ SessionReviewForm::quotableWords($review->quotable) }}</dd>
</dl>
