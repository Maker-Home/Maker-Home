{{--
    The page a reauthentication's emailed link sends the browser on to (App\Http\Controllers\ConfirmLink\ShowOpenedReauthenticationLink):
    what is about to be done, in the server's own words, and one button. The press sends the kept form's
    state and the way to the kept form's own address with its method, where the dialog's middleware gives
    the reauthentication and sends the kept action in the same request. It carries nothing the person typed. Its
    button is switched off once pressed, by the committed script assets/sendOnce.js. It is drawn in the
    layout of the face the kept form belongs to (App\Support\Admin\Face).
--}}
<x-layouts.face :face="$face" title="Confirm it is you">
    <div class="page-header d-print-none">
        <h1 class="page-title">Confirm it is you</h1>
    </div>
    <div class="card" data-testid="confirmLinkOpened">
        <div class="card-body">
            <p class="fw-bold" data-testid="reauthentication-action">{{ $landing->action }}</p>
            @if ($records !== [])
                <ul data-testid="reauthenticationRecords">
                    @foreach ($records as $record)
                        <li>{{ $record }}</li>
                    @endforeach
                </ul>
            @endif
            <p>Press Confirm to do it. Your link counts for this one action.</p>
            <div class="btn-list">
                <form method="post" action="{{ $address }}" data-mh-page>
                    @csrf
                    @if (! in_array($method, ['GET', 'POST'], true))
                        @method($method)
                    @endif
                    <input type="hidden" name="{{ \App\Services\Admin\Reauthentications::STATE_FIELD }}" value="{{ $state }}">
                    <input type="hidden" name="{{ $wayField }}" value="{{ $way }}">
                    <button type="submit" class="btn btn-primary">Confirm</button>
                </form>
                <a class="btn btn-link" href="{{ route($face->homeRoute()) }}">Cancel</a>
            </div>
        </div>
    </div>
</x-layouts.face>
