{{--
    The head every tab of Class demand shares (App\Http\Controllers\Admin\ClassDemand\ClassDemandTabs):
    the page's title, the four tabs, each a page of its own, those the person may not open drawn disabled
    ($disabledTabs). Suggestions, Offers and Applications each open their list's built-in view Open. The people interested in a course are no tab: their page names the tab the strip
    marks ($currentTab, Demand), and every tab's own page marks itself. What the last form left is drawn
    by each tab's page, inside the region its tabs switch, so it does not stay on the next tab. A refusal
    of a row's form is drawn inside the tab's list (admin.classDemand.rowRefusal). A tab switches in place
    (<x-tabs>): the head is the same on every tab and stays, and each tab's page marks what is under it
    with <x-tab-panel> and loads the same scripts.
--}}
@use('App\Http\Controllers\Admin\ClassDemand\ClassDemandTabs')
<x-page-header :title="ClassDemandTabs::TITLE" />
<x-tabs label="Class demand" :tabs="ClassDemandTabs::TABS" :disabled="$disabledTabs" :current="$currentTab ?? null" class="mb-3"
        :queries="['admin.classDemand.suggestions' => ClassDemandTabs::openQuery(), 'admin.classDemand.offers' => ClassDemandTabs::openQuery(), 'admin.classDemand.applications' => ClassDemandTabs::openQuery()]" />
