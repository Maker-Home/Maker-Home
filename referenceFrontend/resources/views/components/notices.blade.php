{{--
    The page's notice (docs/codingStandards.md, Pages): the sentence a write flashed for what it did, and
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
--}}
@props(['drawn' => null])
@php
    $said = app(\App\Support\Kit\PageNotices::class)->take($drawn);
@endphp
@if ($said !== null && $said['done'] !== null)
    <div class="alert alert-success" role="status" data-mh-notice data-testid="done">{{ $said['done'] }}</div>
@endif
@if ($said !== null && $said['refusal'] !== null)
    <x-refusal :refusal="$said['refusal']" notice />
@endif
