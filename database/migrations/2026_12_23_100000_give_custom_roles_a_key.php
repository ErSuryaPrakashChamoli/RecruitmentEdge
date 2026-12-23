<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Roles made on the Roles page had no key, so they were missing wherever roles are chosen by key (a salary approval
 * level). From now on RoleAssignmentService gives a new role its key; this gives the older ones theirs the same way:
 * custom_ and the name in small letters joined by underscores, _2, _3 … when the client already has it.
 *
 * Only in a client that holds every built-in key. Where one is missing, an unkeyed role may be that built-in role,
 * renamed before keys existed, and only identity:restore-role-key may give it its key (it needs the key empty); the
 * roles there stay as they are and identity:audit keeps listing them. Frozen copy of the rules, query builder only;
 * never changes a key already set. Data rollback is a backup restore.
 */
return new class extends Migration
{
    private const array BUILT_IN_KEYS = ['chro', 'vp_hr', 'manager', 'assistant_manager', 'recruiter', 'employee'];

    public function up(): void
    {
        $tenantIds = DB::table('roles')->whereNull('key')->distinct()->pluck('tenant_id');

        foreach ($tenantIds as $tenantId) {
            $taken = DB::table('roles')->where('tenant_id', $tenantId)->whereNotNull('key')->pluck('key')->all();

            if (array_diff(self::BUILT_IN_KEYS, $taken) !== []) {
                continue;
            }

            $unkeyed = DB::table('roles')->where('tenant_id', $tenantId)->whereNull('key')->orderBy('id')->get(['id', 'name']);

            foreach ($unkeyed as $role) {
                $base = 'custom_'.(rtrim(substr(Str::slug((string) $role->name, '_'), 0, 40), '_') ?: 'role');
                $key = $base;

                for ($suffix = 2; in_array($key, $taken, true); $suffix++) {
                    $key = "{$base}_{$suffix}";
                }

                DB::table('roles')->where('id', $role->id)->whereNull('key')->update(['key' => $key, 'updated_at' => now()]);
                $taken[] = $key;
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        //
    }
};
