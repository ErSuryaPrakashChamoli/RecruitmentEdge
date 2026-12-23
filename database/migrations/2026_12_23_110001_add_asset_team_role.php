<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const string PERMISSION = 'assets.prepare';

    private const string ROLE_KEY = 'asset_team';

    private const string ROLE_NAME = 'Asset Team';

    /**
     * The asset team's login (owner's decision, 2026-12-23): a ready-made "Asset Team" role holding only
     * assets.prepare, in every organisation that has its default roles, and the permission for CHRO, who holds every
     * permission. Additive: an organisation that already has a role of that name made by its administrator keeps it as
     * it is and gets no second one; nothing is synced or removed. New organisations get both from RolePermissionSeeder.
     */
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['name' => self::PERMISSION, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);

        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->where('guard_name', 'web')->value('id');

        foreach (DB::table('roles')->where('key', 'chro')->get(['id', 'tenant_id']) as $chro) {
            DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $chro->id, 'permission_id' => $permissionId]);

            $taken = DB::table('roles')->where('tenant_id', $chro->tenant_id)
                ->where(fn ($roles) => $roles->where('key', self::ROLE_KEY)->orWhere(fn ($named) => $named->where('name', self::ROLE_NAME)->where('guard_name', 'web')))
                ->exists();

            if ($taken) {
                continue;
            }

            $roleId = DB::table('roles')->insertGetId([
                'tenant_id' => $chro->tenant_id,
                'name' => self::ROLE_NAME,
                'guard_name' => 'web',
                'key' => self::ROLE_KEY,
                'is_protected' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        //
    }
};
