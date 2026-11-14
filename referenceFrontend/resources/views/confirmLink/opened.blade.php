{{--
    The page a fresh proof's emailed link sends the browser on to (App\Http\Controllers\ConfirmLink\ShowOpenedProofLink):
    what is about to be done, in the server's own words, and one button. The press sends the kept form's
    state and the way to the kept form's own address with its method, where the dialog's middleware gives
    the proof and sends the kept action in the same request. It carries nothing the person typed. Its
    button is switched off once pressed, by the committed script assets/sendOnce.js. It is drawn in the
    layout of the face the kept form belongs to (App\Support\Admin\Face).
--}}
<x-layouts.face :face="$face" title="Confirm it is you">
    <x-slot:scripts>
        <script src="/assets/sendOnce.js?v={{ (int) filemtime(public_path('assets/sendOnce.js')) }}" defer></script>
    </x-slot:scripts>
    <div class="page-header d-print-none">
        <h1 class="page-title">Confirm it is you</h1>
    </div>
    <div class="card" data-testid="confirmLinkOpened">
        <div class="card-body">
            <p class="fw-bold" data-testid="proof-action">{{ $landing->action }}</p>
            @if ($landing->records !== [])
                <ul data-testid="proofRecords">
                    @foreach ($landing->records as $record)
                        <li>{{ $record }}</li>
                    @endforeach
                </ul>
            @endif
            <p>Press Confirm to do it. Your link counts for this one action.</p>
            <div class="btn-list">
                <form method="post" action="{{ $address }}" data-mh-send-once>
                    @csrf
                    @if (! in_array($form->method, ['GET', 'POST'], true))
                        @method($form->method)
                    @endif
                    <input type="hidden" name="{{ \App\Services\Admin\FreshProofs::STATE_FIELD }}" value="{{ $form->state }}">
                    <input type="hidden" name="{{ $wayField }}" value="{{ $way }}">
                    <button type="submit" class="btn btn-primary">Confirm</button>
                </form>
                <a class="btn btn-link" href="{{ route($face->homeRoute()) }}">Cancel</a>
            </div>
        </div>
    </div>
</x-layouts.face>
