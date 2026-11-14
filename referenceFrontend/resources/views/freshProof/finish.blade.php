{{--
    The form that waited on the sign-in pages, offered once to send again now the proof or the second
    factor is given (App\Http\Controllers\FreshProof\FinishFreshProof). It carries only the state: what
    the person typed is put back on the frontend's own server (App\Http\Middleware\ResumeAfterFreshProof).
    Its button is switched off once pressed, by the committed script assets/sendOnce.js.
    It is drawn in the layout of the face the waiting form or page belongs to (App\Support\Admin\Face).
--}}
@php($secondFactor = $pending->kind === \App\Support\Admin\ProofKind::SecondFactor)
<x-layouts.face :face="\App\Support\Admin\Face::of($pending->path)" title="Finish">
    <x-slot:scripts>
        <script src="/assets/sendOnce.js?v={{ (int) filemtime(public_path('assets/sendOnce.js')) }}" defer></script>
    </x-slot:scripts>
    <div class="page-header d-print-none">
        <h1 class="page-title">{{ $secondFactor ? 'Your second factor was given' : 'Your proof was given' }}</h1>
    </div>
    <div class="card" data-testid="finishAction">
        <div class="card-body">
            <p>{{ $secondFactor ? 'Press Finish to do what you asked.' : 'Press Finish to do what you asked. The proof counts for this one action.' }}</p>
            <form method="post" action="{{ $pending->path }}" data-mh-send-once>
                @csrf
                @if ($pending->method !== 'POST')
                    @method($pending->method)
                @endif
                <input type="hidden" name="{{ \App\Services\Admin\FreshProofs::STATE_FIELD }}" value="{{ $state }}">
                <button type="submit" class="btn btn-primary">Finish</button>
            </form>
        </div>
    </div>
</x-layouts.face>
