{{--
    The three steps of joining, drawn with the kit's steps, the one a person is at marked: 1 their
    details, 2 the agreements, 3 the payment ($at).
--}}
<ol class="steps steps-counter mb-4" aria-label="How joining goes" data-testid="joinSteps">
    @foreach (['Your details', 'Sign the agreements', 'Pay'] as $number => $step)
        <li @class(['step-item', 'active' => $number + 1 === $at]) @if ($number + 1 === $at) aria-current="step" @endif>{{ $step }}</li>
    @endforeach
</ol>
