{{--
    The head every tab of the Demand page shares: the page's title and the four tabs, each a page of its own,
    which switch in place. $disabledTabs are the tabs the person may not open, drawn disabled; $currentTab the
    tab the strip marks, which the people interested in a program, no tab themselves, name as Demand.
    Suggestions, Offers and Applications each open on their list's built-in view Open. What the last form left
    is drawn by each tab's page inside the region the tabs switch, so it does not stay on the next tab, and a
    refusal of a row's form is drawn inside the tab's list.
--}}
@use('App\Http\Controllers\Admin\Demand\DemandTabs')
<x-page-header :title="DemandTabs::TITLE" />
<x-tabs label="Demand" :tabs="DemandTabs::TABS" :disabled="$disabledTabs" :current="$currentTab ?? null" class="mb-3"
        :queries="['admin.demand.suggestions' => DemandTabs::openQuery(), 'admin.demand.offers' => DemandTabs::openQuery(), 'admin.demand.applications' => DemandTabs::openQuery()]" />
