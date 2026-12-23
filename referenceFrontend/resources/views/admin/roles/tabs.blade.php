{{--
    The strip of tabs the four pages about roles share (ADM-3): the roles, who holds which, the permissions and
    the age bands. Each page draws its header as the part tabHead, since the four differ.
--}}
<x-tabs label="Roles and permissions" class="mb-3" :tabs="[
    'admin.roles.index' => 'Roles',
    'admin.roles.holdings' => 'Who has which role',
    'admin.roles.permissions' => 'Permissions',
    'admin.roles.ageBands' => 'Age groups',
]" />
