{{--
    The plan chosen and the form that starts joining on it (App\Http\Controllers\Public\Join\ShowPlan), at
    the reading width, under the organization's name: the way back to the plans, the plan's price as money
    is written and how many it covers, what it grants where it is limited (public.join.planLimits), its description as text with its line breaks, then the form. A visitor types the
    three things asked (the legal name, the email and the date of birth), the email address twice ("Email" and "Confirm email", which must match), and may
    add the rest now or later on their profile. A display name left empty is the legal name. The inputs are named as
    startMembershipPurchase names its fields (App\Http\Controllers\Public\Join\JoinInput), so a field the
    server finds at fault is marked (<x-field>). Above the form a person with an account is
    offered to sign in and come back here. A person signed in ($signedIn) sees no field but the date of
    birth where their record holds none ($asksDateOfBirth): they join as themselves by one press. An
    address put back by "Change it" ($emailPutBack) fills the first email field, and the second is typed again. A refusal is drawn above the form in the server's words; an address on file
    (accountExists) adds the way to sign in and the way to the forgotten password page, which sends a link
    to set a password to that address. While the organization offers referrals ($referralsOn) the form ends
    with "Referral code (optional)", for a visitor and a person signed in alike, filled with the code a
    member's link carried here ($referralCode, JoinReferral), and the way back to the plans keeps it; nothing
    says whether a code is known. It is a plain form and works with script off.
--}}
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Public\Join\JoinInput')
@use('App\Http\Controllers\Public\Join\JoinReferral')
@use('App\Http\Controllers\Public\Join\JoinSteps')
@use('App\Http\Controllers\Public\Join\StartJoining')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\PersonNames')
@php
    $refusal = $faults->refusalFor($form);
    $signInHref = route('signIn.start', ['returnTo' => $returnTo], false);
    $title = $plan !== null ? $plan->name : 'Join';
    $priceLine = $plan === null ? '' : implode('. ', array_filter([MembershipWords::price($plan->price, $plan->term), JoinSteps::covers($plan->peopleCovered)]));
    $descriptionLines = $plan === null ? [] : MembershipWords::lines($plan->description);
@endphp
<x-layouts.public :title="$title" width="reading" :site-name="$organizationName" :sign-in-return-to="$returnTo">
    <x-page-header :title="$title" :back="route('join', $referralCode === null ? [] : [JoinReferral::QUERY => $referralCode], false)" back-label="All plans">{{ $priceLine }}</x-page-header>
    @if ($plan !== null)
        @include('public.join.planLimits', ['plan' => $plan])
    @endif
    @if ($descriptionLines !== [])
        <p data-testid="planDescription">@foreach ($descriptionLines as $line){{ $line }}@if (! $loop->last)<br>@endif @endforeach</p>
    @endif
    @if ($readRefusal !== null)
        <x-refusal :refusal="$readRefusal" />
    @elseif (! $plan->publicCanBuy)
        <p data-testid="planNotSold">This plan is not sold online. An admin assigns it at the desk.</p>
    @elseif ($plan->needsApproval)
        <p data-testid="planNeedsApproval">An admin approves each membership on this plan, so it cannot be joined online yet. Ask an admin how to apply.</p>
    @else
        @include('public.join.steps', ['at' => JoinSteps::DETAILS, 'signs' => $asksAgreements])
        @if ($plan->peopleCovered > 1)
            <p data-testid="planHousehold">You join first, as the one who pays. The others in your household are added afterwards, at the desk.</p>
        @endif
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" />
            @if ($refusal->knownCode() === RefusalCode::AccountExists)
                <div class="mb-3" data-testid="joinSignInWay">
                    <p>Sign in with your password and you come back here to join as yourself. No password yet, or forgot it? Ask for a link to set one, sent to that address.</p>
                    <div class="d-flex flex-wrap gap-2">
                        <a class="btn btn-primary" href="{{ $signInHref }}" data-testid="joinSignIn">Sign in</a>
                        <a class="btn mh-btn--soft" href="{{ route('signIn.reset', [], false) }}" data-testid="joinForgotPassword">Forgot your password?</a>
                    </div>
                </div>
            @elseif ($refusal->knownCode() === RefusalCode::AlreadyMember)
                <p class="mb-3"><a href="{{ route('portal.home', [], false) }}" data-testid="joinHome">Go to your home page</a></p>
            @endif
        @endif
        <form method="post" action="{{ route('join.start', ['planId' => $plan->id], false) }}" class="card" novalidate data-testid="joinForm" data-mh-page>
            <div class="card-body">
                @csrf
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                @if ($signedIn)
                    <p data-testid="joinAsYourself">You join as yourself, with the details on your profile. Next you sign the agreements, then you pay.</p>
                    @if ($asksDateOfBirth)
                        <x-field :form="$form" :faults="$faults" field="dateOfBirth" label="Date of birth" type="date" hint="Your profile does not have it yet. Members are 18 or older." autocomplete="bday" />
                    @endif
                    @if ($referralsOn)
                        <x-field :form="$form" :faults="$faults" :field="JoinReferral::FIELD" :name="JoinReferral::FIELD" label="Referral code (optional)" :value="$referralCode" hint="From a member who referred you." :maxlength="JoinReferral::MAX_LENGTH" autocomplete="off" />
                    @endif
                    <button type="submit" class="btn btn-primary w-100" data-testid="joinContinue">Continue</button>
                @else
                    <p data-testid="joinHaveAccount">Have an account already? <a href="{{ $signInHref }}" data-testid="joinHaveAccountSignIn">Sign in</a> and join as yourself.</p>
                    <x-field :form="$form" :faults="$faults" field="legalName" :label="PersonNames::LEGAL_LABEL" required :hint="PersonNames::LEGAL_HINT" autocomplete="name" :maxlength="PersonNames::MAX_LENGTH" />
                    <x-field :form="$form" :faults="$faults" field="displayName" :label="PersonNames::DISPLAY_LABEL" :hint="PersonNames::DISPLAY_HINT_NEW" autocomplete="nickname" :maxlength="PersonNames::MAX_LENGTH" />
                    <x-field :form="$form" :faults="$faults" field="email" label="Email" type="email" :value="$emailPutBack" hint="We send a link here to set up your sign-in, and your receipt." autocomplete="email" />
                    <x-field :form="$form" :faults="$faults" :field="StartJoining::CONFIRM_EMAIL_FIELD" :name="StartJoining::CONFIRM_EMAIL_FIELD" label="Confirm email" type="email" autocomplete="email" />
                    <x-field :form="$form" :faults="$faults" field="dateOfBirth" label="Date of birth" type="date" hint="Members are 18 or older. Under 18, come to the desk with a parent or guardian." autocomplete="bday" />
                    <fieldset class="mb-3" data-testid="joinMore">
                        <legend class="form-label">You can add these now, or later on your profile</legend>
                        <x-field :form="$form" :faults="$faults" field="phone" label="Phone" type="tel" autocomplete="tel" />
                        <fieldset class="mb-3">
                            <legend class="form-label">Postal address</legend>
                            @for ($line = 0; $line < JoinInput::ADDRESS_LINES; $line++)
                                <x-field :form="$form" :faults="$faults" :field="'postalAddress.lines.'.$line" :name="'postalAddress[lines]['.$line.']'" :label="'Address line '.($line + 1)" :autocomplete="'address-line'.($line + 1)" />
                            @endfor
                            <x-field :form="$form" :faults="$faults" field="postalAddress.city" label="City" autocomplete="address-level2" />
                            <x-field :form="$form" :faults="$faults" field="postalAddress.region" label="State or region" autocomplete="address-level1" />
                            <x-field :form="$form" :faults="$faults" field="postalAddress.postalCode" label="Postal code" autocomplete="postal-code" />
                            <x-field :form="$form" :faults="$faults" field="postalAddress.country" label="Country" hint="The two-letter code, such as US." autocomplete="country" />
                        </fieldset>
                        <fieldset class="mb-0">
                            <legend class="form-label">Emergency contact</legend>
                            <x-field :form="$form" :faults="$faults" field="emergencyContact.name" label="Their name" autocomplete="off" />
                            <x-field :form="$form" :faults="$faults" field="emergencyContact.phone" label="Their phone" type="tel" autocomplete="off" />
                            <x-field :form="$form" :faults="$faults" field="emergencyContact.relationship" label="Their relationship to you" autocomplete="off" />
                        </fieldset>
                    </fieldset>
                    @if ($referralsOn)
                        <x-field :form="$form" :faults="$faults" :field="JoinReferral::FIELD" :name="JoinReferral::FIELD" label="Referral code (optional)" :value="$referralCode" hint="From a member who referred you." :maxlength="JoinReferral::MAX_LENGTH" autocomplete="off" />
                    @endif
                    <button type="submit" class="btn btn-primary w-100" data-testid="joinContinue">Continue</button>
                    <p class="form-hint mt-2 mb-0">Nothing is charged yet. Next you sign the agreements, then you pay.</p>
                @endif
            </div>
        </form>
    @endif
</x-layouts.public>
