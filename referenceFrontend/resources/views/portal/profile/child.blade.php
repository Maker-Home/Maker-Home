{{--
    A child's contact details and emergency contact, kept by their guardian
    (App\Http\Controllers\Portal\Profile\ShowChild), a page to read. Its action, Edit their details, opens
    the form's own page (portal.profile.edit) in a modal over this one, and is that page with script off;
    while the old member system still keeps the details (MIG-25) it is offered too, for what the import
    does not bring. Saving closes the modal and redraws the head, which names the child, and the two cards
    of details in place (ShowChild::DETAILS, public/assets/parts.js). Agreements ($agreements) lists each
    agreement with who has signed its two parts and what is still to sign; where the guardian's part is
    to sign, Sign for {child} opens its page in the modal, and signing redraws the card
    (ShowChild::AGREEMENTS). A part already signed offers nothing. After it, the child's certifications
    (portal.profile.certifications), left out where the server does not let the guardian read them.
    Beside Edit their details, Registrations leads to the page of the child's registrations
    (portal.registrations.child).
--}}
@php
    $edit = route('portal.profile.child.edit', ['personId' => $child->id]);
@endphp
<x-layouts.portal :title="$child->displayName">
    <div id="childHead" data-mh-part>
        <x-page-header :title="$child->displayName" :back="route('portal.profile')" back-label="Your profile">
            <x-slot:actions>
                <a class="btn btn-outline-primary" href="{{ route('portal.profile.child.registrations', ['personId' => $child->id]) }}" data-testid="childRegistrations">Registrations</a>
                <a class="btn btn-primary" href="{{ $edit }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowChild::DETAILS }}" data-testid="editDetails">Edit their details</a>
            </x-slot:actions>
        </x-page-header>
    </div>
    @include('admin.shared.done')
    <x-grid>
        @include('portal.profile.details', ['person' => $child, 'own' => false])
        @if ($agreements !== [] || $agreementsRefused !== null)
            <x-card title="Agreements" id="childAgreementsTitle" part="childAgreements" testid="childAgreements" flush>
                @if ($agreementsRefused !== null)
                    <div class="card-body"><x-refusal :refusal="$agreementsRefused" /></div>
                @else
                    <div class="list-group list-group-flush">
                        @foreach ($agreements as $agreement)
                            <div class="list-group-item" data-testid="childAgreementLine">
                                <span class="fw-bold">{{ $agreement['title'] }}:</span> {{ $agreement['stillToSign'] }}
                                @if ($agreement['signedBy'] !== null)
                                    <div data-testid="minorSignedBy">{{ $agreement['signedBy'] }}</div>
                                @endif
                                @if ($agreement['sign'] !== null)
                                    <div class="mt-2"><a class="btn btn-primary" href="{{ $agreement['sign'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowChild::AGREEMENTS }}" data-testid="signForChild">Sign for {{ $child->displayName }}</a></div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-card>
        @endif
        @if ($certifications !== null)
            @include('portal.profile.certifications', ['own' => false, 'name' => $child->displayName, 'part' => \App\Http\Controllers\Portal\Profile\ShowChild::CERTIFICATIONS, 'certificationsRefused' => null])
        @endif
    </x-grid>
</x-layouts.portal>
