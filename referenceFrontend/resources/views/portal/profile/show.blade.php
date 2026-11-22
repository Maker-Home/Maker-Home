{{--
    The person's profile (App\Http\Controllers\Portal\Profile\ShowProfile), a page to read: their contact
    details and emergency contact, their guardians when the record names any, and their children when they
    are a guardian, and their agreements, the liability waiver among them, each on one line: signed, with
    the day, or not signed, with a link to the page that signs it, and where a newer version must be signed
    by a day, that day while they are current or "sign again" once it has come, with a link to sign it; under it a link for each signature
    to the page that shows the text it signed ($agreements). After it, the certifications they hold
    (portal.profile.certifications). For a person under 18 the line says who has
    signed its two parts, and offers nothing to sign while only a parent or guardian's is left. The cards stand side by side on a wide
    screen. The page's action, Edit your details, opens the form's own page
    (portal.profile.edit) in a modal over this one, and is that page with script off; while the old member
    system still keeps the details (MIG-25) it is offered too, for what the import does not bring. The sentence that says a change was
    saved, or that an agreement was signed, is shown here. The photo and the organization's own fields
    are two cards of their own (portal.profile.more); both are changed on the form of the details. The
    page loads public/assets/camera.js, which takes a picture with the device's camera on that form's
    photo when the form opens in the modal here.

    Every press acts in place (public/assets/parts.js): Edit your details redraws the two cards of details,
    the photo's card and the fields' card (ShowProfile::DETAILS), and each way to sign an agreement opens its page in the modal and redraws the
    card of agreements (ShowProfile::AGREEMENTS) once signed.
--}}
@php
    $edit = route('portal.profile.edit');
@endphp
<x-layouts.portal title="Profile">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Profile">
        <x-slot:actions>
            <a class="btn btn-primary" href="{{ $edit }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::DETAILS }}" data-testid="editDetails">Edit your details</a>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <x-grid>
        @include('portal.profile.details', ['own' => true])
        @include('portal.profile.more')
        @if ($agreements !== [] || $agreementsRefused !== null)
            <x-card title="Agreements" id="agreementsTitle" part="profileAgreements" testid="agreements" flush>
                @if ($agreementsRefused !== null)
                    <div class="card-body"><x-refusal :refusal="$agreementsRefused" /></div>
                @else
                    <div class="list-group list-group-flush">
                        @foreach ($agreements as $agreement)
                            <div class="list-group-item" data-testid="agreementLine">
                                <span class="fw-bold">{{ $agreement['title'] }}:</span>
                                @if ($agreement['minor'] !== null && $agreement['sign'] === null && $agreement['signedOn'] === null)
                                    <span data-testid="minorSignedBy">{{ $agreement['minor'] }}</span>
                                @elseif ($agreement['sign'] === null)
                                    {{ $agreement['signedOn'] === null ? 'signed' : 'signed on '.$agreement['signedOn'] }}
                                @elseif ($agreement['signAgainBy'] !== null && $agreement['signedOn'] !== null)
                                    signed on {{ $agreement['signedOn'] }}. Sign again by {{ $agreement['signAgainBy'] }}. <a href="{{ $agreement['sign'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::AGREEMENTS }}">Sign the new version</a>
                                @elseif ($agreement['signAgainBy'] !== null)
                                    sign again. <a href="{{ $agreement['sign'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::AGREEMENTS }}">Sign the new version</a>
                                @else
                                    not signed. <a href="{{ $agreement['sign'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::AGREEMENTS }}">Sign it</a>
                                @endif
                                @if ($agreement['minor'] !== null && ($agreement['sign'] !== null || $agreement['signedOn'] !== null))
                                    <div data-testid="minorSignedBy">{{ $agreement['minor'] }}</div>
                                @endif
                                @if ($agreement['voided'])
                                    <div class="text-secondary" data-testid="agreementVoided">Not counted: signed before the email address was confirmed.</div>
                                @endif
                                @foreach ($agreement['signatures'] as $signature)
                                    <div><a href="{{ $signature['href'] }}" data-testid="signedAgreementLink">View version {{ $signature['versionNumber'] }}, signed on {{ $signature['day'] }}</a></div>
                                @endforeach
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-card>
        @endif
        @include('portal.profile.certifications', ['own' => true, 'name' => $person->displayName, 'part' => \App\Http\Controllers\Portal\Profile\ShowProfile::CERTIFICATIONS])
        @if (($person->guardians ?? []) !== [])
            <x-card title="Your guardians" id="guardiansTitle" testid="guardians" flush>
                <div class="list-group list-group-flush">
                    @foreach ($person->guardians as $guardian)
                        <div class="list-group-item">
                            <div class="fw-bold">{{ $guardian->name }}</div>
                            @if ($guardian->email !== null)
                                <div><a href="mailto:{{ $guardian->email }}">{{ $guardian->email }}</a></div>
                            @endif
                            @if ($guardian->phone !== null)
                                <div><a href="tel:{{ $guardian->phone }}">{{ $guardian->phone }}</a></div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </x-card>
        @endif
        @if (($person->guardianOf ?? []) !== [])
            <x-card title="Your children" id="childrenTitle" testid="children" flush>
                <div class="list-group list-group-flush">
                    @foreach ($person->guardianOf as $child)
                        <a class="list-group-item list-group-item-action" href="{{ route('portal.profile.child', ['personId' => $child->id]) }}">{{ $child->name }}<span class="visually-hidden">: their contact details</span></a>
                    @endforeach
                </div>
            </x-card>
        @endif
    </x-grid>
</x-layouts.portal>
