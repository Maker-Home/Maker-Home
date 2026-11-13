{{-- A sign-in that did not finish: why, in the person's words (App\Enums\SignInRefusal), and the way to try again. --}}
<x-layouts.public title="Sign in">
    <div class="page-header d-print-none">
        <h1 class="page-title">Sign in</h1>
    </div>
    <div class="alert alert-warning" role="alert" data-testid="signInRefused" data-refusal="{{ $refusal->value }}">
        {{ $refusal->message() }}
    </div>
    <a class="btn btn-primary" href="{{ route('signIn.start', ['returnTo' => route('portal.home', [], false)]) }}">Sign in again</a>
</x-layouts.public>
