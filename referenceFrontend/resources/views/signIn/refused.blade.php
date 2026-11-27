{{--
    A sign-in that could not be finished here: why, in the person's words (App\Enums\SignInRefusal), and
    the way to try again. Where the site's own key may not pass sign-ins on, it says too what the site's
    admin does to mend it, since nobody can sign in here until then. The page is the answer, in its own
    words, so its notice (<x-notices>) says nothing the sign-in flashed.
--}}
<x-notices.from :faults="new \App\Support\Admin\FormFaults" />
<x-layouts.public title="Sign in" width="reading">
    <div class="page-header d-print-none">
        <h1 class="page-title">Sign in</h1>
    </div>
    <div class="alert alert-warning" role="alert" data-testid="signInRefused" data-refusal="{{ $refusal->value }}">
        {{ $refusal->message() }}
    </div>
    @if ($refusal === \App\Enums\SignInRefusal::KeyMayNotSignIn)
        <section class="card mb-3" aria-labelledby="keyStepTitle" data-testid="keyMayNotSignIn">
            <div class="card-header"><h2 class="card-title" id="keyStepTitle">For the site's admin</h2></div>
            <div class="card-body">
                <p>This site's key with the member system does not have the permission to pass sign-ins on (<code>system.signIn.pass</code>), and a key's permissions cannot be changed.</p>
                <p class="mb-0">A system admin creates a new key for the site that has it, on the member system's server, with <code>mh client add-key --client=&lt;this site's client id&gt; --for=&lt;their own id&gt; --own-sign-in-pages</code>, which offers to revoke the old one, and puts the new key in this site's settings (<code>MH_FRONTEND_KEY</code>) in its place.</p>
            </div>
        </section>
    @else
        <x-button variant="primary" :href="route('signIn.start', ['returnTo' => route('portal.home', [], false)])">Sign in again</x-button>
    @endif
</x-layouts.public>
