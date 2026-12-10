{{--
    The act a posting to the books offers, where it offers one (App\Http\Controllers\Admin\Accounting\RetryAccountingPosting,
    docs/design.md PAY-15, QBO-5): Retry on a posting that failed or waits for a person, Post again on one deleted
    in the books, each a form of its own that acts in place at the first press and redraws the part the page
    names (`target`), drawn disabled with the kit's words for a person who may not retry. `posting` is the
    posting, `small` draws the button of a row, and `step` marks the form as a step of the modal it stands in,
    which reads its page again and stays open. `when` is a further condition of the page's own, as
    <x-permitted-action> takes it, true where it gives none. Its refusal, in the server's words, stands under it.

        <x-feature::accounting.posting-act :posting="$posting" target="postingsList" small />
--}}
@use('App\Http\Controllers\Admin\Accounting\RetryAccountingPosting')
@use('App\Support\Admin\AccountingWords')
@props(['posting', 'target', 'small' => false, 'step' => false, 'when' => true])
@php
    $faults = \App\Support\Admin\FormFaults::fromSession(app(\Illuminate\Contracts\Session\Session::class));
    $stepMark = new \Illuminate\View\ComponentAttributeBag($step ? ['data-mh-step' => true] : []);
@endphp
@if (AccountingWords::retryable($posting))
    <x-permitted-action operation="retryAccountingPosting" :when="$when" label="Retry" testid="posting-retry" :small="$small">
        <form method="post" action="{{ route('admin.accountingPostings.act', ['postingId' => $posting->id, 'act' => 'retry']) }}" data-mh-target="{{ $target }}" {{ $stepMark }} class="d-inline" data-testid="posting-retry">
            @csrf
            <x-button :small="$small" testid="posting-retryPress">Retry</x-button>
        </form>
    </x-permitted-action>
@elseif (AccountingWords::repostable($posting))
    <x-permitted-action operation="repostAccountingPosting" :when="$when" label="Post again" testid="posting-repost" :small="$small">
        <form method="post" action="{{ route('admin.accountingPostings.act', ['postingId' => $posting->id, 'act' => 'repost']) }}" data-mh-target="{{ $target }}" {{ $stepMark }} class="d-inline" data-testid="posting-repost">
            @csrf
            <x-button :small="$small" testid="posting-repostPress">Post again</x-button>
        </form>
    </x-permitted-action>
@endif
@if ($faults->refusalFor(RetryAccountingPosting::form($posting->id)) !== null)
    <x-refusal :refusal="$faults->refusalFor(RetryAccountingPosting::form($posting->id))" />
@endif
