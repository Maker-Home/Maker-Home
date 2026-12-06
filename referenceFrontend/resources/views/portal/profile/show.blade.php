{{--
    The person's own profile (App\Http\Controllers\Portal\Profile\ShowProfile), a page that is its form, under
    the record head (<x-record-head>, the part #profileHead), which stays in view: Back alone ($steps, to the
    member's home, since no list holds it), the title, Save, which sends the form, with Discard and "Unsaved
    changes", and the links to the page's sections ($sections). The page asks before it is left with changes
    not saved. On a phone the head is the kit's two rows, the links one line that scrolls sideways, and the
    sections one column.

    The section Details is the form (portal.profile.form, the part #profileDetails): the details, the
    emergency contact, More about you and the photo, with the private photo shown beside it. After the form,
    each a section of its own, a card that runs to its edges:
    - Email, for a person who signs in (portal.profile.email, the part #profileEmail): the address they sign
      in with, and the separate address for messages with its own presses, each saved apart from the form.
    - Agreements (the part #profileAgreements), each on one line: signed, with the day, or not signed, with a
      link to the page that signs it, and where a newer version must be signed by a day, that day while they
      are current or "sign again" once it has come, with a link to sign it; under it a link for each signature
      to the page that shows the text it signed ($agreements). For a person under 18 the line says who has
      signed its two parts, and offers nothing to sign while only a parent or guardian's is left. Each way to
      sign opens its page in the modal and redraws the section once signed.
    - Certifications (portal.profile.certifications, the part #profileCertifications).
    - Affiliations (portal.profile.affiliations): the affiliations for a lower price the person holds and held.
    - Your guardians, where the record names any, each with their name and how to reach them.
    - Your children, where they are a guardian, each linked to the child's page.
    The sentence that says a change was saved, or that an agreement was signed, is the notice. The page loads
    public/assets/camera.js, which takes a picture with the device's camera on the photo, and
    public/assets/recordHead.js, the head's script.
--}}
@use('App\Http\Controllers\Portal\Profile\ShowProfile')
@use('App\Http\Controllers\Portal\Profile\UpdateProfile')
<x-layouts.portal title="Profile">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head title="Profile" :steps="$steps" part="profileHead" :form="ShowProfile::FORM_ID" :sections="$sections"
                   :discard="route('portal.profile')" :redraw="ShowProfile::redraws($person)" :changed="$faults->form === UpdateProfile::FORM" />
    <x-kept-line :of="\App\Services\Portal\SecurityForms::NEXT" testid="signInNext" />
    <div class="mh-record">
        <div id="profileDetails" data-mh-part>
            @include('portal.profile.form', ['formId' => ShowProfile::FORM_ID, 'action' => route('portal.profile.update')])
        </div>

        @if (isset($sections['emailSection']))
            @include('portal.profile.email')
        @endif
        @if (isset($sections['agreementsSection']))
            <x-record-section id="agreementsSection" title="Agreements" card flush testid="agreements">
                <div id="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::AGREEMENTS }}" data-mh-part>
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
                </div>
            </x-record-section>
        @endif
        <x-record-section id="certificationsSection" title="Certifications" card flush testid="certifications">
            @include('portal.profile.certifications', ['own' => true, 'name' => $person->displayName, 'part' => ShowProfile::CERTIFICATIONS])
        </x-record-section>
        <x-record-section id="affiliationsSection" title="Affiliations" card flush testid="affiliations">
            @include('portal.profile.affiliations')
        </x-record-section>
        @if (isset($sections['guardiansSection']))
            <x-record-section id="guardiansSection" :title="ShowProfile::SECTIONS['guardiansSection']" card flush testid="guardians">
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
            </x-record-section>
        @endif
        @if (isset($sections['childrenSection']))
            <x-record-section id="childrenSection" :title="ShowProfile::SECTIONS['childrenSection']" card flush testid="children">
                <div class="list-group list-group-flush">
                    @foreach ($person->guardianOf as $child)
                        <a class="list-group-item list-group-item-action" href="{{ route('portal.profile.child', ['personId' => $child->id]) }}">{{ $child->name }}<span class="visually-hidden">: their details</span></a>
                    @endforeach
                </div>
            </x-record-section>
        @endif
    </div>
</x-layouts.portal>
