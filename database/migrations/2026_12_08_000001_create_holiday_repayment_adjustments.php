<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('holiday_repayment_adjustments', function (Blueprint $table) {
            $table->id();
            // The installment FK already cascades from its loan. Avoid a second
            // cascading path from loans for databases such as SQL Server.
            $table->unsignedBigInteger('loan_id');
            $table->foreignId('loan_installment_id')->constrained('loan_installments')->cascadeOnDelete();
            $table->date('holiday_date');
            $table->string('holiday_name');
            $table->date('original_due_date');
            $table->date('rescheduled_due_date');
            $table->decimal('expected_amount', 15, 2);
            $table->decimal('interest_added', 15, 2)->default(0);
            $table->timestamps();
            $table->unique(['loan_installment_id', 'holiday_date'], 'holiday_installment_date_unique');
            $table->index(['holiday_date', 'loan_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('holiday_repayment_adjustments');
    }
};
