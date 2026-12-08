<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HolidayRepaymentAdjustment extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'holiday_date' => 'date',
            'original_due_date' => 'date',
            'rescheduled_due_date' => 'date',
            'expected_amount' => 'decimal:2',
            'interest_added' => 'decimal:2',
        ];
    }

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    public function installment()
    {
        return $this->belongsTo(LoanInstallment::class, 'loan_installment_id');
    }
}
