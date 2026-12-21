<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A salary structure to start from for every client in India that has none (owner, 2026-12-19): "Standard", the
     * default, as a new client gets it. The components are those of HumIQ's Standard structure: Basic 40% of the CTC, HRA 50%
     * of Basic, conveyance typed for each person, the rest special allowance. The company's PF, ESI and welfare fund are part
     * of the CTC; gratuity and variable pay are over it until an administrator says otherwise on Templates & Setup > Salary
     * Structures.
     *
     * Offers already released keep their letter and have no breakup; a draft gets one when it is next saved or released.
     */
    private const array COMPONENTS = [
        ['key' => 'basic', 'name' => 'Basic', 'type' => 'earning', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 40.0, 'minimum' => null, 'maximum' => null, 'editable' => false],
        ['key' => 'house_rent_allowance', 'name' => 'House rent allowance (HRA)', 'type' => 'earning', 'category' => 'hra', 'calculation' => 'percent_of_basic', 'value' => 50.0, 'minimum' => null, 'maximum' => null, 'editable' => false],
        ['key' => 'conveyance_allowance', 'name' => 'Conveyance allowance', 'type' => 'earning', 'category' => 'other', 'calculation' => 'per_offer', 'value' => null, 'minimum' => null, 'maximum' => null, 'editable' => true],
        ['key' => 'special_allowance', 'name' => 'Special allowance', 'type' => 'earning', 'category' => 'other', 'calculation' => 'balance', 'value' => null, 'minimum' => null, 'maximum' => null, 'editable' => false],
    ];

    private const array STATUTORY = [
        'pf' => ['on' => true, 'optional' => true, 'basis' => 'ceiling'],
        'esi' => ['on' => true, 'optional' => true],
        'gratuity' => ['on' => true, 'optional' => true, 'in_ctc' => false],
        'bonus' => ['on' => false, 'optional' => true],
        'pt' => ['on' => true, 'optional' => true],
        'lwf' => ['on' => true, 'optional' => true],
        'variable' => ['in_ctc' => false],
        'income_tax' => ['in_letter' => false],
    ];

    public function up(): void
    {
        $clients = DB::table('tenants')
            ->whereIn('country', ['IN', 'in'])
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('salary_structures')->whereColumn('salary_structures.tenant_id', 'tenants.id'))
            ->orderBy('id')
            ->pluck('id');

        foreach ($clients as $tenantId) {
            DB::table('salary_structures')->insert([
                'tenant_id' => $tenantId,
                'name' => 'Standard',
                'components' => json_encode(self::COMPONENTS, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                'statutory' => json_encode(self::STATUTORY, JSON_THROW_ON_ERROR),
                'is_default' => true,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Nothing to undo: the structure is the client's own from here on, and offers may have been made with it.
     */
    public function down(): void {}
};
