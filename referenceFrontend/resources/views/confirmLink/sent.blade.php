{{--
    The answer to "Email me a link" in the dialog (App\Http\Controllers\ConfirmLink\RequestProofLink): the
    link is sent to the person's sign-in address and is to be opened in this browser. A second press asks
    for another link with the same fields, none of them a secret. It is drawn in the layout of the face the
    kept form belongs to (App\Support\Admin\Face), with that face's way home.
--}}
<x-layouts.face :face="$face" title="Check your email">
    <x-slot:scripts>
        <script src="/assets/sendOnce.js?v={{ (int) filemtime(public_path('assets/sendOnce.js')) }}" defer></script>
    </x-slot:scripts>
    <div class="page-header d-print-none">
        <h1 class="page-title">Check your email</h1>
    </div>
    <div class="card" data-testid="confirmLinkSent">
        <div class="card-body">
            <p>We sent a link to your sign-in email address. Open it in this browser, where you are signed in, and press Confirm on the page it opens. The link works for a few minutes.</p>
            <div class="btn-list">
                <form method="post" action="{{ route('confirmLink.request') }}" data-mh-send-once>
                    @csrf
                    <input type="hidden" name="{{ \App\Http\Controllers\ConfirmLink\RequestProofLink::PROOF_FIELD }}" value="{{ $form->freshProofId }}">
                    <input type="hidden" name="{{ \App\Http\Controllers\ConfirmLink\RequestProofLink::STATE_FIELD }}" value="{{ $form->state }}">
                    <input type="hidden" name="{{ \App\Http\Controllers\ConfirmLink\RequestProofLink::METHOD_FIELD }}" value="{{ $form->method }}">
                    <input type="hidden" name="{{ \App\Http\Controllers\ConfirmLink\RequestProofLink::PATH_FIELD }}" value="{{ $form->path }}">
                    <button type="submit" class="btn btn-secondary">Send another link</button>
                </form>
                <a class="btn btn-link" href="{{ route($face->homeRoute()) }}">{{ $face->homeLabel() }}</a>
            </div>
        </div>
    </div>
</x-layouts.face>
