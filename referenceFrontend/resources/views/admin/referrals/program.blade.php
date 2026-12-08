{{--
    The form of the referral program (App\Http\Controllers\Admin\Referrals\ShowReferralProgram, REF-1, REF-2,
    OPS-9): $settings are the four settings as read, each with its version tag, by key, or null where
    $readRefused, the refusal of a read fit to show, stands in the form's place; $currency is the organization's,
    which the credit is in. Referrals, On or Off; Reward, Free months or Credit; Free months, a whole number; and
    Credit, an amount; each with the value it was drawn with kept beside it, so Save sends only what was chosen
    or typed otherwise. It is a form's own page (<x-modal-page>): the card Referral program's Edit opens it in a
    modal, and it is a page of its own with script off. Save asks a reauthentication, as every setting does, and
    is drawn disabled where the person may not set settings (setSetting).
--}}
@use('App\ApiClient\ReferralRewardType')
@use('App\Http\Controllers\Admin\Referrals\ReferralProgram')
@use('App\Http\Controllers\Admin\Referrals\SaveReferralProgram')
@use('App\Http\Controllers\Admin\Referrals\ShowReferralProgram')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Admin\RecordTags')
@php
    $form = SaveReferralProgram::FORM;
    $credit = $settings === null ? null : ReferralProgram::number($settings, ReferralProgram::CREDIT_AMOUNT);
    $drawn = $settings === null ? [] : [
        ReferralProgram::ON => ReferralProgram::on($settings) ? SaveReferralProgram::ON : SaveReferralProgram::OFF,
        ReferralProgram::REWARD => ReferralProgram::reward($settings)->value,
        ReferralProgram::FREE_MONTHS => (string) (ReferralProgram::number($settings, ReferralProgram::FREE_MONTHS) ?? ''),
        ReferralProgram::CREDIT_AMOUNT => $credit === null || $currency === null ? '' : MoneyAmount::typed($credit, $currency),
    ];
    $again = $faults->form === $form;
    $shown = static fn (string $key): string => $again && is_string(old(SaveReferralProgram::FIELDS[$key])) ? old(SaveReferralProgram::FIELDS[$key]) : $drawn[$key];
@endphp
<x-layouts.admin :title="ShowReferralProgram::TITLE" width="reading">
    <x-modal-page operation="setSetting" :title="ShowReferralProgram::TITLE" id="referralProgramForm" testid="referralProgramForm" save="Save"
                  :back="route('admin.referrals')" :action="route('admin.referrals.program.save')"
                  :refusal="$readRefused ?? $faults->refusalFor($form)" :save-disabled="$readRefused !== null ? 'The referral program could not be read.' : null">
        <x-slot:line>A member who refers a new member is given the reward once the referral qualifies.</x-slot:line>
        @if ($readRefused === null)
            @foreach (SaveReferralProgram::FIELDS as $key => $field)
                <x-record-tag :etag="RecordTags::forForm(request(), $form, $settings[$key]->etag ?? null, $key)" :of="$key" />
                <input type="hidden" name="{{ SaveReferralProgram::drawn($field) }}" value="{{ $drawn[$key] }}">
            @endforeach
            <x-choices name="on" id="referralProgramOn" label="Referrals" :value="$shown(ReferralProgram::ON)" :form="$form" :faults="$faults" field="on" testid="referralsOn"
                       :choices="[SaveReferralProgram::ON => 'On', SaveReferralProgram::OFF => 'Off']" hint="On, each member in good standing has a referral link and code, and a join with one is recorded." :hide-label="false" />
            <x-choices name="reward" id="referralProgramReward" label="Reward" :value="$shown(ReferralProgram::REWARD)" :form="$form" :faults="$faults" field="reward" testid="referralReward"
                       :choices="[ReferralRewardType::FreeMonths->value => 'Free months', ReferralRewardType::Credit->value => 'Credit']" :hide-label="false" />
            <x-field :form="$form" :faults="$faults" field="freeMonths" label="Free months" type="number" width="short" :value="$shown(ReferralProgram::FREE_MONTHS)" min="1" step="1" inputmode="numeric" hint="Given where the reward is free months." testid="referralFreeMonths">
                <x-slot:suffix><span class="input-group-text">months</span></x-slot:suffix>
            </x-field>
            <x-field :form="$form" :faults="$faults" field="creditAmount" :label="'Credit, in '.$currency" width="short" :value="$shown(ReferralProgram::CREDIT_AMOUNT)" inputmode="decimal" autocomplete="off" hint="Given where the reward is credit. It is ordinary credit, named Referral reward." testid="referralCreditAmount" />
        @endif
    </x-modal-page>
</x-layouts.admin>
