{{--
    A child's page, which their guardian keeps (App\Http\Controllers\Portal\Profile\ShowChild), a page that is
    the child's form, under the record head (<x-record-head>, the part #childHead), which stays in view: Back
    alone ($steps, to the guardian's own profile), the child's name, Save, which sends the form, with Discard
    and "Unsaved changes", and the links to the page's sections ($sections). The page asks before it is left
    with changes not saved.

    The section Details is the form (portal.profile.form, the part #childDetails): Name and contact, with the
    email address their messages go to, and Emergency contact. Saving redraws the head, which names the child,
    and the form in place (\App\Http\Controllers\Portal\Profile\ShowChild::DETAILS). After the form, each a section of its own:
    - Agreements ($agreements), each agreement with who has signed its two parts and what is still to sign;
      where the guardian's part is to sign, Sign for {child} opens its page in the modal, and signing redraws
      the section (\App\Http\Controllers\Portal\Profile\ShowChild::AGREEMENTS). A part already signed offers nothing.
    - Certifications (portal.profile.certifications), left out where the server does not let the guardian
      read them.
    - Registrations, a card, Classes and events, that leads to the page of the child's registrations
      (portal.profile.child.registrations).
--}}
@use('App\Http\Controllers\Portal\Profile\ShowChild')
@use('App\Http\Controllers\Portal\Profile\UpdateChild')
<x-layouts.portal :title="$child->displayName">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$child->displayName" :steps="$steps" part="childHead" :form="ShowChild::FORM_ID" :sections="$sections"
                   :discard="route('portal.profile.child', ['personId' => $child->id])" :redraw="\App\Http\Controllers\Portal\Profile\ShowChild::DETAILS" :changed="$faults->form === UpdateChild::FORM" />
    <div class="mh-record">
        <div id="childDetails" data-mh-part>
            @include('portal.profile.form', ['formId' => ShowChild::FORM_ID, 'action' => route('portal.profile.updateChild', ['personId' => $child->id])])
        </div>

        @if (isset($sections['agreementsSection']))
            <x-record-section id="agreementsSection" title="Agreements" card flush testid="childAgreementsSection">
                <div id="{{ \App\Http\Controllers\Portal\Profile\ShowChild::AGREEMENTS }}" data-mh-part data-testid="childAgreements">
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
                                        <div class="mt-2"><x-button variant="primary" :href="$agreement['sign']" modal :target="\App\Http\Controllers\Portal\Profile\ShowChild::AGREEMENTS" testid="signForChild">Sign for {{ $child->displayName }}</x-button></div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </x-record-section>
        @endif
        @if ($certifications !== null)
            <x-record-section id="certificationsSection" title="Certifications" card flush testid="certifications">
                @include('portal.profile.certifications', ['own' => false, 'name' => $child->displayName, 'part' => ShowChild::CERTIFICATIONS, 'certificationsRefused' => null])
            </x-record-section>
        @endif
        <x-record-section id="registrationsSection" title="Registrations" testid="registrations">
            <x-card title="Classes and events" id="childRegistrationsTitle" :level="3">
                <p>The classes and events {{ $child->displayName }} is registered for, and any no-show to acknowledge.</p>
                <x-button :href="route('portal.profile.child.registrations', ['personId' => $child->id])" testid="childRegistrations">See their registrations</x-button>
            </x-card>
        </x-record-section>
    </div>
</x-layouts.portal>
