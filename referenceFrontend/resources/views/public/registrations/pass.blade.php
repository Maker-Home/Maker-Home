{{--
    The page the class pass's link opens (App\Http\Controllers\Public\Registrations\ShowRegistrationPass):
    the title; the class's title, a line that it moved where it did, each meeting's day and time and
    where it is held, or, with no event read, the line that the details are in the confirmation email;
    then the pass. The pass is drawn by public/assets/pass.js from the part of the address after `#`, which
    no server sees: in its holder (#passCode) the script draws the QR code, or shows the hidden line that
    the link is not complete, or, where the encoder cannot be loaded, the hidden line that the code could
    not be drawn; with script off the <noscript> line says to turn it on. Print is drawn hidden, and the
    script shows it once the code is drawn, so it never stands as a button that does nothing. Under the
    code, what to do with it, and that only the newest pass works. For a class canceled or over, one line
    in place of the pass, with no code and no Print, and pass.js is not loaded.

    Its stylesheet, public/assets/pass.css, sets the code's size and what is printed: the class's title,
    its times and place, the code 6 cm wide, and what to do with it. The page has no form.
--}}
@use('App\Http\Controllers\Public\Registrations\ShowRegistrationPass')
<x-layouts.public :title="ShowRegistrationPass::TITLE" width="reading" :site-name="$organizationName">
    <x-slot:scripts>
        <link rel="stylesheet" href="/assets/pass.css?v={{ (int) filemtime(public_path('assets/pass.css')) }}">
        @if ($ended === null)
            <script src="{{ $encoder }}" defer></script>
            <script src="/assets/pass.js?v={{ (int) filemtime(public_path('assets/pass.js')) }}" defer></script>
        @endif
    </x-slot:scripts>
    <x-page-header :title="ShowRegistrationPass::TITLE" class="mh-pass__screen" />
    <div class="card mh-pass" data-testid="pass">
        <div class="card-body">
            @if ($event === null)
                <p class="mh-pass__screen" data-testid="passNoDetails">{{ ShowRegistrationPass::NO_DETAILS }}</p>
            @else
                <h2 class="h2 mh-pass__title" data-testid="passClass">{{ $event->title }}</h2>
                @if ($moved)
                    <p class="mh-pass__screen" data-testid="passMoved">{{ ShowRegistrationPass::MOVED }}</p>
                @endif
                @if ($meetings !== [])
                    <ul class="list-unstyled mb-2" data-testid="passWhen">
                        @foreach ($meetings as $meeting)
                            <li>{{ $meeting }}</li>
                        @endforeach
                    </ul>
                @endif
                @if ($where !== [])
                    <p class="mb-3" data-testid="passWhere">{{ implode(' · ', $where) }}</p>
                @endif
            @endif
            @if ($ended !== null)
                <p class="mb-0" data-testid="passEnded">{{ $ended }}</p>
            @else
                <div class="mh-pass__code" data-testid="passCodeArea">
                    <div id="passCode" class="mh-pass__holder" data-mh-pass-code>
                        <noscript><p class="mb-0">Turn on JavaScript to show your pass.</p></noscript>
                        <p class="mb-0" data-mh-pass-incomplete hidden>This link is not complete. Open the link in your confirmation email again.</p>
                        <p class="mb-0" data-mh-pass-failed hidden>The code could not be drawn. Reload the page.</p>
                    </div>
                </div>
                <p class="mh-pass__show" data-testid="passShowIt">{{ ShowRegistrationPass::SHOW_IT }}</p>
                <p class="mh-pass__screen">
                    <button type="button" class="btn btn-primary" data-mh-pass-print data-testid="passPrint" hidden>Print</button>
                </p>
                <p class="mb-0 text-secondary mh-pass__screen" data-testid="passNewest">{{ ShowRegistrationPass::NEWEST }}</p>
            @endif
        </div>
    </div>
</x-layouts.public>
