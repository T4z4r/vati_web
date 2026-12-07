<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('name');
            $table->timestamps();
        });
        DB::table('system_settings')->insertOrIgnore([
            'key' => 'forward_holiday_repayments', 'value' => '1', 'type' => 'boolean',
            'group' => 'business_rules',
            'description' => 'Automatically skip public holidays and add TZS 2,500 interest per skipped holiday.',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('holidays');
        DB::table('system_settings')->where('key', 'forward_holiday_repayments')->delete();
    }
};
