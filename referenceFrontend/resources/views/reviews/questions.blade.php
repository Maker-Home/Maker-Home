{{--
    The fields of a session review (App\Support\Portal\SessionReviewForm, EVT-47), drawn inside the form of the
    page a review's link opens (public.sessionReviews.show) and of the person's page of it in the portal
    (portal.sessionReviews.show): each of $review's questions in order, a scale as five labeled choices that
    wrap on a phone, Yes or No as two, and words as a text area of at most 2,000 characters, none chosen
    to start; each carrying its type beside it; then the fixed question whether the words may be quoted,
    Yes or No, not chosen. A field the server refused is marked with its words, and what was typed is put
    back ($faults). $prefix keeps the fields' ids apart.
--}}
@use('App\ApiClient\SessionReviewQuestionType')
@use('App\Support\Portal\SessionReviewForm')
@php
    $form = SessionReviewForm::FORM;
    $redrawn = $faults->form === $form;
    $chosen = static function (string $field) use ($redrawn): ?string {
        $typed = $redrawn ? old($field) : null;

        return is_string($typed) ? $typed : null;
    };
@endphp
@foreach ($review->questions ?? [] as $question)
    @php($field = SessionReviewForm::ANSWERS.'.'.$question->key)
    <input type="hidden" name="{{ SessionReviewForm::QUESTIONS }}[{{ $question->key }}]" value="{{ SessionReviewForm::typeOf($question) }}">
    @if ($question->type === SessionReviewQuestionType::Text)
        <x-field :form="$form" :faults="$faults" :field="$field" :id="$prefix.'-'.$question->key" :label="$question->text" type="textarea" rows="4" :maxlength="SessionReviewForm::TEXT_MAX" :testid="'reviewWords-'.$question->key" />
    @else
        <x-choices class="mb-3" :name="SessionReviewForm::ANSWERS.'['.$question->key.']'" :id="$prefix.'-'.$question->key" :label="$question->text"
                   :choices="$question->type === SessionReviewQuestionType::Scale ? SessionReviewForm::SCALE : SessionReviewForm::YES_NO"
                   :value="$chosen($field)" :form="$form" :field="$field" :faults="$faults" :testid="'reviewChoice-'.$question->key" />
    @endif
@endforeach
<x-choices class="mb-3" :name="SessionReviewForm::QUOTABLE" :id="$prefix.'-quotable'" :label="SessionReviewForm::QUOTE_QUESTION" :choices="SessionReviewForm::YES_NO"
           :value="$chosen(SessionReviewForm::QUOTABLE)" :form="$form" :field="SessionReviewForm::QUOTABLE" :faults="$faults" testid="reviewQuotable" />
