<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->decimal('holiday_interest_amount', 15, 2)->default(0)->after('interest_amount');
        });

        DB::table('system_settings')
            ->where('key', 'forward_holiday_repayments')
            ->update([
                'value' => '1',
                'description' => 'Automatically skip public holidays and add TZS 2,500 interest per skipped holiday.',
            ]);
        Cache::forget('system_settings');
    }

    public function down(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->dropColumn('holiday_interest_amount');
        });

        DB::table('system_settings')
            ->where('key', 'forward_holiday_repayments')
            ->update(['value' => '0']);
    }
};
