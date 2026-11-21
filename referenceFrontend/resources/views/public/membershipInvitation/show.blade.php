{{--
    The page an invitation to take a place on a plan opens (App\Http\Controllers\Public\MembershipInvitation\ShowMembershipInvitation,
    MEM-2, D271): who invited the person to which plan, and that the adults on a plan see each other's payments,
    classes and visits. Where the person pays for a membership of their own, it says above Accept, from the read
    alone, that accepting ends it and what of it goes back to the payment method or is kept as their credit, and
    the form carries the refund it showed, and the invitation's version tag as read (App\Support\Admin\RecordTags);
    nothing is offered to choose. It asks their date of birth, and offers
    Accept and Decline. After an answer it says what
    became of it. Where the browser holds no token for the invitation, it says to open the link from the message
    again.
--}}
@use('App\Http\Controllers\Public\MembershipInvitation\ShowMembershipInvitation')
<x-layouts.public :title="ShowMembershipInvitation::TITLE" width="reading">
    <x-page-header :title="ShowMembershipInvitation::TITLE" />
    @if ($faults->refusalFor(ShowMembershipInvitation::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowMembershipInvitation::FORM)" />
    @endif
    <x-card title="A place on a membership" id="membershipInvitationTitle" testid="membershipInvitation">
        @if ($answered !== null)
            <p class="mb-0" data-testid="membershipInvitationAnswered">{{ $answered }}</p>
        @elseif (! $hasToken || $invitation === null)
            <p class="mb-0" data-testid="membershipInvitationOpenAgain">This page needs the link from your message. Open that link again.</p>
        @else
            <p data-testid="membershipInvitationWho">{{ $invitation->payer->name ?? 'Someone' }} invited you to their {{ $invitation->plan->name }} membership with {{ $organizationName }}. The adults on this plan can see each other's payments, classes and visits.</p>
            @php($fault = $faults->fieldFor(ShowMembershipInvitation::FORM, 'dateOfBirth'))
            <form method="post" action="{{ route('membershipInvitation.response', ['membershipInvitationId' => $invitation->id], false) }}" autocomplete="off" data-testid="membershipInvitationForm" data-mh-page>
                @csrf
                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowMembershipInvitation::FORM, $invitation->etag)" />
                <div class="mb-3">
                    <label class="form-label" for="membershipInvitation-dateOfBirth">Date of birth</label>
                    <input type="date" @class(['form-control', 'is-invalid' => $fault !== null]) id="membershipInvitation-dateOfBirth" name="dateOfBirth"
                           value="{{ $faults->form === ShowMembershipInvitation::FORM && is_string(old('dateOfBirth')) ? old('dateOfBirth') : '' }}"
                           aria-describedby="membershipInvitation-dateOfBirth-hint{{ $fault !== null ? ' membershipInvitation-dateOfBirth-error' : '' }}" @if ($fault !== null) aria-invalid="true" @endif>
                    <div class="form-hint" id="membershipInvitation-dateOfBirth-hint">Needed to accept.</div>
                    @if ($fault !== null)
                        <div class="invalid-feedback" id="membershipInvitation-dateOfBirth-error">{{ $fault }}</div>
                    @endif
                </div>
                @if ($invitation->ownMembership !== null)
                    <div class="mb-3" data-testid="membershipInvitationOwnMembership">
                        @foreach (ShowMembershipInvitation::ownMembershipLines($invitation->ownMembership) as $line)
                            <p @class(['mb-0' => $loop->last, 'mb-1' => ! $loop->last])>{{ $line }}</p>
                        @endforeach
                    </div>
                    <input type="hidden" name="refundAmount" value="{{ $invitation->ownMembership->refundAmount->amount }}">
                    <input type="hidden" name="refundCurrency" value="{{ $invitation->ownMembership->refundAmount->currency }}">
                @endif
                <div class="d-flex flex-wrap gap-2">
                    <button type="submit" name="response" value="accepted" class="btn btn-primary" data-testid="membershipInvitationAccept">Accept</button>
                    <button type="submit" name="response" value="declined" class="btn btn-outline-secondary" data-testid="membershipInvitationDecline">Decline</button>
                </div>
            </form>
        @endif
    </x-card>
</x-layouts.public>
