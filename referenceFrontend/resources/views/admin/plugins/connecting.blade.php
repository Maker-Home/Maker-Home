{{--
    The step between Connect and the company (App\Http\Controllers\Admin\Plugins\ShowPluginConnecting,
    INT-17): the link to the company's address where the admin grants access ($address), and Back to the
    plugin's page ($back). The company sends the admin back to this site once they have answered.
--}}
<x-layouts.admin title="Grant access" width="reading">
    <x-page-header title="Grant access" :back="$back" back-label="Back to the plugin" />
    <x-card title="At the company" id="connectingTitle" testid="connecting">
        <p>Sign in at the company and grant access. You come back here once you have answered.</p>
        <x-button variant="primary" :href="$address" testid="grantAccess">Continue</x-button>
    </x-card>
</x-layouts.admin>
