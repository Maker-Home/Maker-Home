{{--
    The steps of joining, drawn with the kit's steps, the one a person is at marked: their details, with
    the agreements where the joining asks any ($signs), and the payment. $at is the step's words, one of
    JoinSteps' DETAILS, DETAILS_AND_AGREEMENTS and PAY.
--}}
@use('App\Http\Controllers\Public\Join\JoinSteps')
<ol class="steps steps-counter mb-4" aria-label="How joining goes" data-testid="joinSteps">
    @foreach (JoinSteps::steps($signs) as $step)
        <li @class(['step-item', 'active' => $step === $at]) @if ($step === $at) aria-current="step" @endif>{{ $step }}</li>
    @endforeach
</ol>
