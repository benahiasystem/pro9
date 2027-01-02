<?php

use App\Models\Tenant\Establishment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Ecommerce\Models\Tenant\PickupBranch;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_pickup_branches', function (Blueprint $table) {
            $table->unsignedBigInteger('establishment_id')->nullable()->index();
        });

        // Link legacy synced branches only when name and address resolve to one establishment.
        PickupBranch::query()->whereNull('establishment_id')->orderBy('id')->chunkById(100, function ($branches) {
            foreach ($branches as $branch) {
                $matches = Establishment::query()
                    ->where('description', $branch->name)
                    ->where(function ($query) use ($branch) {
                        if ($branch->address === null || trim((string) $branch->address) === '') {
                            $query->whereNull('trade_address')->orWhere('trade_address', '');
                        } else {
                            $query->where('trade_address', $branch->address);
                        }
                    })
                    ->limit(2)
                    ->pluck('id');

                if ($matches->count() === 1) {
                    $branch->establishment_id = (int) $matches->first();
                    $branch->save();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_pickup_branches', function (Blueprint $table) {
            $table->dropIndex(['establishment_id']);
            $table->dropColumn('establishment_id');
        });
    }
};
