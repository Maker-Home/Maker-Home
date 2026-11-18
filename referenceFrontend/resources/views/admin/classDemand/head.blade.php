{{--
    The head every tab of Class demand shares (App\Http\Controllers\Admin\ClassDemand\ClassDemandTabs):
    the page's title, the four tabs, each a page of its own, those the person may not open drawn disabled
    ($disabledTabs); what the last form left; and the refusal of a row's form (Close, Accept, Decline),
    shown at the top in the server's words.
--}}
@use('App\Http\Controllers\Admin\ClassDemand\ClassDemandTabs')
<x-page-header :title="ClassDemandTabs::TITLE" />
<x-tabs label="Class demand" :tabs="ClassDemandTabs::TABS" :disabled="$disabledTabs" class="mb-3" />
@include('admin.shared.done')
@if ($faults->form !== null && preg_match('/^(closeRequest|acceptOffer|declineOffer)-/', $faults->form) === 1 && $faults->refusal !== null)
    <div class="mb-3" data-testid="rowRefused"><x-refusal :refusal="$faults->refusal" /></div>
@endif
