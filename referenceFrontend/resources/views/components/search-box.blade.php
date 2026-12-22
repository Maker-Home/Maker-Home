{{--
    The search box in the header of the admin's and the member's areas (docs/design.md D212), drawn after
    the brand and the menu: the kit's combobox (<x-combobox>) with its list laid over the page under the
    box (`float`). Its source is the area's results page (`action`), so with script off Enter opens that
    page. With script, public/assets/combobox.js asks that same page by POST as a person types, from two
    letters, and shows its groups in the list, each line a link; the arrow keys move through the lines,
    Enter opens the highlighted one, or the results page with none, and Escape closes the list and then
    empties the box. "/" puts the focus in it (public/assets/search.js). It is drawn from 77.5rem up. Below
    that the header shows the magnifier, which opens the same combobox in a bar under the header
    (<x-search-bar>).
--}}
@use('App\Support\Search\SearchGroupWords')
@props(['action'])
<div class="mh-search mh-search--box" data-testid="searchBox">
    <x-combobox :source="$action" label="Search" hide-label placeholder="Search" id="headerSearch" float opens :keys="SearchGroupWords::KEYS" data-mh-search />
</div>
