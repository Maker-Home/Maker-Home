{{--
    The form that waited for a fresh proof, offered once to send again now the proof is given
    (App\Http\Controllers\FreshProof\FinishFreshProof). It carries only the state: what the person typed
    is put back on the frontend's own server (App\Http\Middleware\ResumeAfterFreshProof).
--}}
<x-layouts.admin title="Finish">
    <div class="page-header d-print-none">
        <h1 class="page-title">Your proof was given</h1>
    </div>
    <div class="card" data-testid="finishAction">
        <div class="card-body">
            <p>Press Finish to do what you asked. The proof counts for this one action.</p>
            <form method="post" action="{{ $pending->path }}">
                @csrf
                @if ($pending->method !== 'POST')
                    @method($pending->method)
                @endif
                <input type="hidden" name="{{ \App\Services\Admin\FreshProofs::STATE_FIELD }}" value="{{ $state }}">
                <button type="submit" class="btn btn-primary">Finish</button>
            </form>
        </div>
    </div>
</x-layouts.admin>
