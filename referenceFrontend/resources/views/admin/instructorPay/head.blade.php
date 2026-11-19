{{--
    The head every tab of the treasurer's page of instructor pay shares
    (App\Http\Controllers\Admin\InstructorPay\InstructorPayTabs): the page's title and its tabs, each a
    page of its own, those the person may not open drawn disabled ($disabledTabs). What the last form left
    is drawn by each tab's page, inside the region its tabs switch, so it does not stay on the next tab. A
    tab switches in place (<x-tabs>): the head is the same on every tab and stays, and each tab's page
    marks what is under it with <x-tab-panel>.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPayTabs')
<x-page-header :title="InstructorPayTabs::TITLE" />
<x-tabs :label="InstructorPayTabs::TITLE" :tabs="InstructorPayTabs::TABS" :disabled="$disabledTabs" class="mb-3" />
