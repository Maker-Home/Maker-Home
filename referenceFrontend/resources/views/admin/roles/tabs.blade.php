{{--
    The strip of tabs the four pages about roles share, so each leads to the others: the roles, who holds
    which, the permissions and the age bands. The page shown is marked by its own route. A tab switches in
    place (<x-tabs>): each page draws its header as the part tabHead, since the four differ, and marks what
    is under the strip with <x-tab-panel>.
--}}
<x-tabs label="Roles and permissions" class="mb-3" :tabs="[
    'admin.roles.index' => 'Roles',
    'admin.roles.holdings' => 'Who has which role',
    'admin.roles.permissions' => 'Permissions',
    'admin.roles.ageBands' => 'Age groups',
]" />
