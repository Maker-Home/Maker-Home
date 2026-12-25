{{--
    The page's notice (`docs/reference/frontend.md`, How a write is answered): the sentence a write flashed for what it did, and
    a refusal it flashed that names no form, in the server's words (App\Support\Kit\PageNotices). The page
    shell writes it once, before the page's head, on every page of every layout; the box of a form's own
    page (<x-modal-page>) and of a page that stays in the modal writes it in the box instead, and the shell
    then draws none. No view draws one of its own.

    With script off each is a line before the page's h1: the done line a status (role="status"), the
    refusal an alert (role="alert", <x-refusal notice>), which stays. Each is marked data-mh-notice, and
    public/assets/parts.js says it in the shell's one place for notices, where a success
    leaves after six seconds and a refusal stays until it is closed; a refusal that holds a way on (a
    button to sign in again) stays in the page as it is.

    `drawn` is a refusal the box draws beside its own form, which is then not said again here.

    Where a call of this load was refused for a rate limit (App\Services\Api\OverLimitWait, SEC-48), one line
    says so first, with how long to wait, and every refusal of that code in the page says nothing of its own
    (<x-refusal>), so the page keeps its header and shows the one line.
--}}
@props(['drawn' => null])
@php
    $said = app(\App\Support\Kit\PageNotices::class)->take($drawn);
    $overLimit = app(\App\Services\Api\OverLimitWait::class)->sentence();
@endphp
@if ($overLimit !== null)
    <div class="alert alert-warning" role="alert" data-mh-notice data-testid="overLimit">{{ $overLimit }}</div>
@endif
@if ($said !== null && $said['done'] !== null)
    <div class="alert alert-success" role="status" data-mh-notice data-testid="done">{{ $said['done'] }}</div>
@endif
@if ($said !== null && $said['refusal'] !== null && ($overLimit === null || $said['refusal']->code !== \App\ApiClient\RefusalCode::OverLimit->value))
    <x-refusal :refusal="$said['refusal']" notice />
@endif
