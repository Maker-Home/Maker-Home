{{--
    A session review's answers, read back once it is sent (EVT-47): each of $review's questions, as it was
    asked, with its answer in words, "Not answered" for one left empty, and last the fixed question whether
    the words may be quoted.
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
