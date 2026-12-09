<?php

namespace App\Models;

use App\Enums\LoanStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Loan extends Model
{
    use HasFactory;

    protected $guarded = [];

    public function getAmountReceivableAttribute(): string
    {
        if ($this->calc_amount_receivable !== null) {
            return number_format((float) $this->calc_amount_receivable, 2, '.', '');
        }

        return number_format(round((float) $this->principal_amount
            - (float) ($this->calc_security_amount ?? 0)
            - (float) ($this->calc_charges ?? $this->total_fees_and_vat ?? 0), 2), 2, '.', '');
    }

    public function getSecurityDeductionAttribute(): string
    {
        if ($this->calc_amount_receivable !== null) {
            $charges = (float) ($this->calc_charges ?? $this->total_fees_and_vat ?? 0);

            return number_format(max(0, round((float) $this->principal_amount - $charges - (float) $this->calc_amount_receivable, 2)), 2, '.', '');
        }

        return number_format((float) ($this->calc_security_amount ?? 0), 2, '.', '');
    }

    public function getEffectiveStatusAttribute(): LoanStatus
    {
        if ($this->status === LoanStatus::OVERDUE) {
            return LoanStatus::OVERDUE;
        }

        if ($this->status !== LoanStatus::ACTIVE) {
            return $this->status;
        }

        $hasPastDueUnpaidRepayment = array_key_exists('has_past_due_unpaid_repayment', $this->attributes)
            ? (bool) $this->attributes['has_past_due_unpaid_repayment']
            : $this->installments()->unpaidPastDue()->exists();

        return $hasPastDueUnpaidRepayment ? LoanStatus::OVERDUE : $this->status;
    }

    public function scopeOverdue(Builder $query): Builder
    {
        return $query->where(function (Builder $query) {
            $query->where('loans.status', LoanStatus::OVERDUE->value)
                ->orWhere(function (Builder $query) {
                    $query->where('loans.status', LoanStatus::ACTIVE->value)
                        ->whereHas('installments', fn (Builder $installments) => $installments->unpaidPastDue());
                });
        });
    }

    public function scopeActiveOrOverdue(Builder $query): Builder
    {
        return $query->where(function (Builder $query) {
            $query->whereIn('loans.status', [LoanStatus::ACTIVE->value, LoanStatus::OVERDUE->value]);
        });
    }

    public function scopeWithOverdueStatus(Builder $query): Builder
    {
        return $query->withExists([
            'installments as has_past_due_unpaid_repayment' => fn (Builder $installments) => $installments->unpaidPastDue(),
        ]);
    }

    protected function casts(): array
    {
        return [
            'status' => LoanStatus::class,
            'disbursement_date' => 'date',
            'first_payment_date' => 'date',
            'maturity_date' => 'date',
            'principal_amount' => 'decimal:2',
            'adjusted_principal_amount' => 'decimal:2',
            'interest_amount' => 'decimal:2',
            'total_repayment' => 'decimal:2',
            'principal_balance' => 'decimal:2',
            'interest_balance' => 'decimal:2',
            'total_balance' => 'decimal:2',
            'interest_rate' => 'decimal:4',
            'admission_fee' => 'decimal:2',
            'processing_fee' => 'decimal:2',
            'transaction_charges' => 'decimal:2',
            'other_charges' => 'decimal:2',
            'total_fees_and_vat' => 'decimal:2',
            'weekly_installment' => 'decimal:2',
            'refinancing_amount' => 'decimal:2',
            'increment_amount' => 'decimal:2',
            'calc_insurance_fee' => 'decimal:2',
            'calc_vat' => 'decimal:2',
            'calc_security_amount' => 'decimal:2',
            'calc_charges' => 'decimal:2',
            'calc_amount_receivable' => 'decimal:2',
        ];
    }

    public function application()
    {
        return $this->belongsTo(LoanApplication::class, 'loan_application_id');
    }

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function group()
    {
        return $this->belongsTo(MemberGroup::class);
    }

    public function product()
    {
        return $this->belongsTo(LoanProduct::class, 'loan_product_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function installments()
    {
        return $this->hasMany(LoanInstallment::class);
    }

    public function holidayRepaymentAdjustments()
    {
        return $this->hasMany(HolidayRepaymentAdjustment::class)
            ->with('installment')
            ->orderBy('holiday_date')
            ->orderBy('loan_installment_id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function disbursement()
    {
        return $this->hasOne(LoanDisbursement::class);
    }

    public function defaultNotices()
    {
        return $this->hasMany(LoanDefaultNotice::class);
    }

    public function clearance()
    {
        return $this->hasOne(LoanClearance::class);
    }

    public function settlement()
    {
        return $this->hasOne(LoanSettlement::class);
    }

    public function cycles()
    {
        return $this->hasMany(LoanCycle::class);
    }

    public function currentCycle()
    {
        return $this->hasOne(LoanCycle::class)->where('status', 'active')->latest();
    }

    public function mainCycle()
    {
        return $this->hasOne(LoanCycle::class)->where('is_main_cycle', true);
    }

    public function refinancingCycle()
    {
        return $this->hasOne(LoanCycle::class)->where('is_refinancing_cycle', true);
    }

    public function installmentRecords()
    {
        return $this->hasMany(LoanInstallmentRecord::class);
    }

    public function securityTransactions()
    {
        return $this->hasMany(LoanSecurityTransaction::class);
    }

    public function getTotalSecurityAmountAttribute()
    {
        return $this->securityTransactions()
            ->where('security_amount', '>', 0)
            ->sum('security_amount');
    }

    public function getCurrentSecurityBalanceAttribute()
    {
        return $this->securityTransactions()
            ->latest('transaction_date')
            ->value('balance') ?? 0;
    }
}
