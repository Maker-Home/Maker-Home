{{--
    An admin page whose operation the API refused (PRM-8): the refusal ($refusal) in the API's own words,
    under $title. A record not found and one the person may not reach read the same. The one refused page
    of the admin screens.
--}}
<x-layouts.admin :title="$title">
    <x-page-header :title="$title" />
    <x-refusal :refusal="$refusal" />
    <x-button :href="route('admin.home')">Back to the admin home</x-button>
</x-layouts.admin>
