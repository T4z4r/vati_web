<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loan_installments', function (Blueprint $table) {
            $table->date('original_due_date')->nullable();
        });

        DB::table('loans')->orderBy('id')->chunkById(100, function ($loans) {
            foreach ($loans as $loan) {
                $frequency = DB::table('loan_products')
                    ->where('id', $loan->loan_product_id)
                    ->value('repayment_frequency');
                $weekly = $frequency === 'weekly';
                $anchor = DB::table('holiday_repayment_adjustments as adjustments')
                    ->join('loan_installments as installments', 'installments.id', '=', 'adjustments.loan_installment_id')
                    ->where('adjustments.loan_id', $loan->id)
                    ->orderBy('installments.installment_number')
                    ->orderBy('adjustments.holiday_date')
                    ->select('installments.installment_number', 'adjustments.original_due_date')
                    ->first();
                $installments = DB::table('loan_installments')
                    ->where('loan_id', $loan->id)
                    ->orderBy('installment_number')
                    ->get(['id', 'installment_number', 'due_date']);

                if ($installments->isEmpty()) {
                    continue;
                }

                if ($anchor) {
                    $steps = max(0, (int) $anchor->installment_number - 1);
                    $baseDate = CarbonImmutable::parse($anchor->original_due_date);
                    $baseDate = $weekly ? $baseDate->subWeeks($steps) : $baseDate->subMonthsNoOverflow($steps);
                } else {
                    $baseDate = CarbonImmutable::parse($loan->first_payment_date ?: $installments->first()->due_date);
                }

                foreach ($installments as $installment) {
                    $steps = max(0, (int) $installment->installment_number - 1);
                    $originalDate = $weekly ? $baseDate->addWeeks($steps) : $baseDate->addMonthsNoOverflow($steps);
                    DB::table('loan_installments')->where('id', $installment->id)->update([
                        'original_due_date' => $originalDate->toDateString(),
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('loan_installments', function (Blueprint $table) {
            $table->dropColumn('original_due_date');
        });
    }
};
