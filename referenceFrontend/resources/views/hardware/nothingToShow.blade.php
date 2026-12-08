{{--
    The page of a browser set up as hardware whose type has no screen here
    (App\Http\Controllers\Hardware\ShowHardware): its title, heard by a screen reader alone, and one
    line that names the hardware ($name) and says there is nothing to show. $siteName is the
    organization's name and $organizationLogo its logo, read as the hardware.
--}}
@use('App\Support\Hardware\PresenceWords')
<x-layouts.page :title="PresenceWords::HARDWARE_TITLE" :site-name="$siteName" :organization-logo="$organizationLogo" width="reading" kiosk>
    <x-page-header :title="PresenceWords::HARDWARE_TITLE" visually-hidden />
    <p class="mt-4" data-testid="hardwareNothingToShow">{{ PresenceWords::nothingToShow($name) }}</p>
</x-layouts.page>
