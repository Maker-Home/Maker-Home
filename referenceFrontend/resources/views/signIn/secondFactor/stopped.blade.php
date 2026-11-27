{{--
    A step after the first factor that cannot go on (App\Services\SignIn\SecondFactorStepPage::stopped()):
    the server's words, and the way to start again. A sign-in that waited too long, or a link that no
    longer works, can only be started again; any other refusal, a wait among them, can also be tried
    again from the step's own address.
--}}
<x-layouts.public title="Your second factor" width="reading">
    <div class="page-header d-print-none">
        <h1 class="page-title">Your second factor</h1>
    </div>
    <x-alert tone="warning" role="alert" data-testid="secondFactorStopped" data-code="{{ $refusal->code }}">
        {{ $refusal->message }}
    </x-alert>
    <div class="btn-list">
        @unless ($ranOut)
            <x-button variant="primary" :href="$tryAgain">Try again</x-button>
        @endunless
        <x-button :variant="$ranOut ? 'primary' : 'secondary'" :href="$startAgain">Start again</x-button>
    </div>
</x-layouts.public>
