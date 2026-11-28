{{--
    What a record's page that is its form draws under its form's refusal where the Save was refused because
    the record changed since the page read it (`changedSinceRead`) or was sent with no tag (`ifMatchNeeded`):
    the way to the record as it stands now, in a new tab ($current, its page's address), and that what was
    typed is kept here, to copy over. The form keeps the tag it was sent with, so every later Save is refused
    the same way until the page is read again. Any other refusal, or none, draws nothing. $refusal is the
    form's refusal (App\Support\Api\ShownRefusal), or null.
--}}
@props(['refusal', 'current'])
@if ($refusal !== null && in_array($refusal->knownCode(), [\App\ApiClient\RefusalCode::ChangedSinceRead, \App\ApiClient\RefusalCode::IfMatchNeeded], true))
    <p class="mb-3"><a href="{{ $current }}" target="_blank" rel="noopener" data-testid="openCurrentVersion">Open the current version</a></p>
    <p class="text-secondary mb-3" data-testid="typedKept">What you typed is kept here. Copy it, then open the current version and make your change there.</p>
@endif
