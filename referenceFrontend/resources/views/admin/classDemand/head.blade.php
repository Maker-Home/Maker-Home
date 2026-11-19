{{--
    The head every tab of Class demand shares (App\Http\Controllers\Admin\ClassDemand\ClassDemandTabs):
    the page's title, the five tabs, each a page of its own, those the person may not open drawn disabled
    ($disabledTabs); and what the last form left. A refusal of a row's form is drawn inside the tab's list
    (admin.classDemand.rowRefusal).
--}}
@use('App\Http\Controllers\Admin\ClassDemand\ClassDemandTabs')
<x-page-header :title="ClassDemandTabs::TITLE" />
<x-tabs label="Class demand" :tabs="ClassDemandTabs::TABS" :disabled="$disabledTabs" class="mb-3" />
@include('admin.shared.done')
