{{--
    The two tabs of the Billing switch page, drawn under its header: Memberships
    (App\Http\Controllers\Admin\BillingSwitch\ListBillerSwitches) and Storage billed at the store
    (App\Http\Controllers\Admin\BillingSwitch\ListStorageAtTheStore). A tab the person lacks the permission
    for is drawn as a tab that cannot be opened, with the kit's sentence. A tab switches in place
    (<x-tabs>): both pages draw the same header, mark what is under the strip with <x-tab-panel>, and load
    the same scripts.
--}}
@use('App\ApiClient\PermissionKey')
@inject('person', 'App\Services\Admin\CurrentPerson')
@php
    $disabled = \App\Support\Kit\NoPermission::tabs([
        'admin.billingSwitch.index' => PermissionKey::MoneyBillerSwitchView,
        'admin.billingSwitch.storage' => PermissionKey::MembersRecurringItemList,
    ], $person->holds(...));
@endphp
<x-tabs label="Billing switch pages" :tabs="['admin.billingSwitch.index' => 'Memberships', 'admin.billingSwitch.storage' => 'Storage billed at the store']"
        :disabled="$disabled" class="mb-3" data-testid="billingSwitchTabs" />
