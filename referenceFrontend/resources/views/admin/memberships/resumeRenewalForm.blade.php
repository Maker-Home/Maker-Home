{{--
    The "are you sure" box that puts a membership whose renewal is on hold back on its renewal schedule
    (App\Http\Controllers\Admin\Memberships\ResumeRenewal, PAY-7), a line of the head's More on the
    membership's page. It asks for a recent reauthentication when it is sent; after a refusal it is opened
    again with the API's words. Confirm acts in place and redraws the membership's page
    (ShowMembership::FROM_HEAD). It carries the membership's version tag as the page read it
    (App\Support\Admin\RecordTags). It is not a danger act, so it is drawn in the primary colour.
--}}
@use('App\Http\Controllers\Admin\Memberships\ResumeRenewal')
<x-confirm-action item id="resumeRenewal" testid="resumeRenewalForm" label="Resume renewal" title="Resume renewal?" confirm="Resume renewal" tone="primary"
                  :action="route('admin.memberships.resumeRenewal', ['membershipId' => $membership->id, ...$kept])" :opens="$faults->refusalFor(ResumeRenewal::FORM) !== null"
                  :target="\App\Http\Controllers\Admin\Memberships\ShowMembership::FROM_HEAD"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), ResumeRenewal::FORM, $membership->etag)">
    <x-slot:fields>@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
    @include('admin.shared.formRefusal', ['form' => ResumeRenewal::FORM])
    <p class="text-secondary">This membership renews again, and the member is charged for the next term at the next billing run. You may be asked to confirm it is you.</p>
</x-confirm-action>
