{{--
    The head every tab of the treasurer's page Reimbursements shares
    (App\Http\Controllers\Admin\Reimbursements\ReimbursementsTabs, PAY-78): the page's title and its tabs, Waiting,
    To pay and All, each a page of its own, those the person may not open drawn disabled ($disabledTabs). A tab
    switches in place (<x-tabs>): the head is the same on every tab and stays, and each tab's page marks what is
    under it with <x-tab-panel>.
--}}
@use('App\Http\Controllers\Admin\Reimbursements\ReimbursementsTabs')
<x-page-header :title="ReimbursementsTabs::TITLE" />
<x-tabs :label="ReimbursementsTabs::TITLE" :tabs="ReimbursementsTabs::TABS" :disabled="$disabledTabs" class="mb-3" />
