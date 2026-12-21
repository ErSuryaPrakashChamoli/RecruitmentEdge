<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const string PERMISSION = 'offer-letters.manage';

    /**
     * Offer letters (the templates, and own wording for one offer) get a permission of their own; everyone else who
     * manages offers only chooses one of the letters. CHRO and VP HR (by their immutable keys) receive it in every tenant,
     * and so does every role that manages the templates today through settings.manage, so nobody loses them. Additive:
     * never syncs, never removes. Fresh installs get it from RolePermissionSeeder.
     */
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['name' => self::PERMISSION, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);

        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->where('guard_name', 'web')->value('id');

        $roleIds = DB::table('roles')->whereIn('key', ['chro', 'vp_hr'])->pluck('id')
            ->merge(DB::table('role_has_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->where('permissions.name', 'settings.manage')
                ->pluck('role_has_permissions.role_id'))
            ->unique();

        foreach ($roleIds as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        //
    }
};
