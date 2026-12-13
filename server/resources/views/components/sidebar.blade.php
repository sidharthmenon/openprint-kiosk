<div class="py-2">
    <x-menu-group>
        <x-menu label="Dashboard" route="home">
            <x-filament::icon icon="heroicon-o-home" />
        </x-menu>
    </x-menu-group>

    <x-menu-group label="Print service" :permissions="['admin:shops:view', 'admin:orders:view']">
        <x-menu label="Shops" permissions="admin:shops:view" route="admin.shops">
            <x-filament::icon icon="heroicon-o-building-storefront" />
        </x-menu>
        <x-menu label="Orders" permissions="admin:orders:view" route="admin.orders">
            <x-filament::icon icon="heroicon-o-printer" />
        </x-menu>
    </x-menu-group>

    <x-menu-group label="Administration" :permissions="['admin:users:view', 'admin:roles:view']">
        <x-menu label="Users" permissions="admin:users:view" route="admin.users">
            <x-filament::icon icon="heroicon-o-users" />
        </x-menu>
        <x-menu label="Roles" permissions="admin:roles:view" route="admin.roles">
            <x-filament::icon icon="heroicon-o-shield-check" />
        </x-menu>
    </x-menu-group>
</div>
