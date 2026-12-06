{{--
    What a press said beyond its one-line notice, drawn in the part the press redraws on the page it leads
    back to (docs/codingStandards.md, Pages: a write that succeeds is answered once): the words the press
    kept for the next page under the name $of (App\Services\Admin\FormOutcome::keep(), with `words`), as
    the amounts a cancel gave back. Nothing is drawn where the press kept none. In a flush card ($card) it
    stands in a card body of its own.
--}}
@props(['of', 'card' => false, 'testid' => 'keptLine'])
@php
    $words = app(\App\Services\Admin\AdminFeedback::class)->kept($of)['words'] ?? null;
@endphp
@if ($words !== null)
    @if ($card)
        <div class="card-body py-2"><p class="mb-0 text-secondary" data-testid="{{ $testid }}">{{ $words }}</p></div>
    @else
        <p class="text-secondary" data-testid="{{ $testid }}">{{ $words }}</p>
    @endif
@endif
