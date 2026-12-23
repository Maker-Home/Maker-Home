{{--
    The page of a browser set up as hardware whose type has no screen here: one line that names the hardware
    ($name) and says there is nothing to show (HW-13). $siteName and $organizationLogo are the
    organization's, read as the hardware.
--}}
@use('App\Support\Hardware\PresenceWords')
<x-layouts.page :title="PresenceWords::HARDWARE_TITLE" :site-name="$siteName" :organization-logo="$organizationLogo" width="reading" kiosk>
    <x-page-header :title="PresenceWords::HARDWARE_TITLE" visually-hidden />
    <p class="mt-4" data-testid="hardwareNothingToShow">{{ PresenceWords::nothingToShow($name) }}</p>
</x-layouts.page>
