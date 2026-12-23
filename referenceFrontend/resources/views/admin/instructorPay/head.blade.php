{{--
    The head every tab of the treasurer's page of instructor pay shares: the page's title and its tabs, each a
    page of its own, which switch in place. $disabledTabs are the tabs the person may not open, drawn disabled.
    What the last form left is drawn by each tab's page inside the region the tabs switch, so it does not stay
    on the next tab; the head is the same on every tab and stays.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPayTabs')
<x-page-header :title="InstructorPayTabs::TITLE" />
<x-tabs :label="InstructorPayTabs::TITLE" :tabs="InstructorPayTabs::TABS" :disabled="$disabledTabs" class="mb-3" />
