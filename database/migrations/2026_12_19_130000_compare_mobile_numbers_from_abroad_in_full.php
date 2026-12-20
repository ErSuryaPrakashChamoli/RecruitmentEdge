<?php

use App\Services\PhoneNumber;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Numbers outside India were compared by their last ten digits, so "+971 50 123 4567" and "050 123 4567" were two
     * people. They are now compared in full; only those rows change, Indian numbers keep their ten digits.
     */
    public function up(): void
    {
        DB::table('candidates')
            ->join('tenants', 'tenants.id', '=', 'candidates.tenant_id')
            ->select(['candidates.id', 'candidates.mobile', 'candidates.alternate_mobile', 'candidates.mobile_normalized', 'candidates.alternate_mobile_normalized', 'tenants.country'])
            ->chunkById(500, function ($candidates): void {
                foreach ($candidates as $candidate) {
                    $keys = [
                        'mobile_normalized' => PhoneNumber::key($candidate->mobile, $candidate->country),
                        'alternate_mobile_normalized' => PhoneNumber::key($candidate->alternate_mobile, $candidate->country),
                    ];

                    if ($keys !== ['mobile_normalized' => $candidate->mobile_normalized, 'alternate_mobile_normalized' => $candidate->alternate_mobile_normalized]) {
                        DB::table('candidates')->where('id', $candidate->id)->update($keys);
                    }
                }
            }, 'candidates.id', 'id');
    }

    /**
     * Nothing to undo: the keys are derived from the numbers, which are unchanged.
     */
    public function down(): void {}
};
