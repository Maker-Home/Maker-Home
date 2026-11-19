{{--
    One agreement of a joining on a page of its own (App\Http\Controllers\Public\Join\ShowJoiningAgreement),
    at the reading width: the way back to the joining, the steps, which agreement of how many ($step), the
    whole text as plain text, one paragraph a line, and at its foot the form: the required tick box "I have
    read this and I agree.", the full name typed as it is signed, and one button (docs/design.md D282). A refusal of the form is drawn above the name, in
    the server's words, with the name typed put back. It is a plain form and works with script off.
--}}
@use('App\Http\Controllers\Public\Join\JoinSteps')
@use('App\Support\Admin\IdempotencyKeys')
@php($refusal = $faults->refusalFor($form))
<x-layouts.public :title="$title" width="reading">
    <section aria-labelledby="agreementTitle" data-testid="joinAgreementPage">
        <x-page-header :title="$title" :back="$back" :back-label="JoinSteps::BACK_LABEL" title-id="agreementTitle">{{ $step }}</x-page-header>
        @include('public.join.steps', ['at' => JoinSteps::SIGN, 'signs' => true])
        @if ($textRefusal !== null)
            <x-refusal :refusal="$textRefusal" />
        @else
            <p data-testid="agreementOnce">Read it through, then sign it at the foot. You sign it once, and it is kept on your profile.</p>
            <section class="card mb-3" aria-label="{{ $title }}" data-testid="agreementText">
                <div class="card-body">
                    @foreach ($paragraphs as $paragraph)
                        <p @class(['mb-0' => $loop->last])>{{ $paragraph }}</p>
                    @endforeach
                </div>
            </section>
            <form method="post" action="{{ $action }}" class="card" data-testid="agreementSignForm" data-mh-page>
                <div class="card-body">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                    @if ($refusal !== null)
                        <x-refusal :refusal="$refusal->withoutFields([\App\Support\Portal\AgreementTick::FIELD, 'nameAsSigned'])" />
                    @endif
                    @include('portal.shared.agreeBox')
                    @include('portal.shared.field', ['field' => 'nameAsSigned', 'name' => 'nameAsSigned', 'label' => 'Full name', 'autocomplete' => 'name', 'hint' => 'Typing your full name and pressing Sign is your signature.'])
                    <button type="submit" class="btn btn-primary w-100" data-testid="agreementSignButton">Sign</button>
                </div>
            </form>
        @endif
    </section>
</x-layouts.public>
