{{--
    The posting line of a record's page (docs/design.md PAY-15, QBO-6): "Books:" and where the record's
    posting stands, Posted with a link to open it in the books, Waiting, or Failed, Waits for a person or
    Deleted in the books with the books' own words of its last fault, with Retry or Post again where it
    offers one (<x-feature::accounting.posting-act>), which redraws the part the page names (`target`), the part the page draws
    the line in. `posting` is the record's posting, as listAccountingPostings gives it for the record;
    nothing is drawn where it is null, as where there is none or the person may not read the postings.
    `books` names the books, the accounting plugin's own name where the page knows it. `step`, inside a
    modal, makes the act a step of the modal.

        <div id="paymentPosting" data-mh-part><x-feature::accounting.posting-line :posting="$posting" target="paymentPosting" :books="$booksName" /></div>
--}}
@use('App\ApiClient\AccountingPostingState')
@use('App\Support\Admin\AccountingWords')
@props(['posting' => null, 'target', 'books' => \App\Services\Admin\AccountingPlugin::BOOKS, 'step' => false])
@if ($posting !== null)
    <p class="mb-1" data-testid="postingLine">
        Books: <x-status :tone="AccountingWords::tone($posting->state)">{{ AccountingWords::state($posting->state) }}</x-status>
        @if ($posting->state === AccountingPostingState::Posted && $posting->externalLink !== null)
            <x-external-link :title="'Open in '.$books" :address="$posting->externalLink" testid="postingOpen" />
        @elseif ($posting->lastFaultWords !== null && $posting->lastFaultWords !== '' && $posting->state !== AccountingPostingState::Posted)
            <span data-testid="postingWords">{{ $posting->lastFaultWords }}</span>
        @endif
    </p>
    <x-feature::accounting.posting-act :posting="$posting" :target="$target" small :step="$step" />
@endif
