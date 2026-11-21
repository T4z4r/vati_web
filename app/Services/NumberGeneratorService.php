<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class NumberGeneratorService
{
    public function member(): string
    {
        return $this->next('members', 'members', 'KRISMO-M');
    }

    public function region(): string
    {
        return $this->next('regions', 'regions', 'KRISMO-REG');
    }

    public function area(): string
    {
        return $this->next('areas', 'areas', 'KRISMO-AREA');
    }

    public function branch(): string
    {
        return $this->next('branches', 'branches', 'KRISMO-BR');
    }

    public function group(): string
    {
        return $this->next('member_groups', 'member_groups', 'KRISMO-GRP');
    }

    public function loanProduct(): string
    {
        return $this->next('loan_products', 'loan_products', 'KRISMO-LP');
    }

    public function application(): string
    {
        return $this->next('loan_applications', 'loan_applications', 'KRISMO-LAF');
    }

    public function loan(): string
    {
        return $this->next('loans', 'loans', 'KRISMO-LN');
    }

    public function payment(): string
    {
        return $this->next('payments', 'payments', 'KRISMO-PAY');
    }

    public function settlement(): string
    {
        return $this->next('loan_settlements', 'loan_settlements', 'KRISMO-STL');
    }

    public function security(): string
    {
        return $this->next('security_transactions', 'security_transactions', 'KRISMO-SEC');
    }

    private function next(string $sequence, string $table, string $prefix): string
    {
        return DB::transaction(function () use ($sequence, $table, $prefix) {
            DB::table('number_sequences')->insertOrIgnore([
                'name' => $sequence,
                'next_value' => ((int) DB::table($table)->max('id')) + 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $row = DB::table('number_sequences')->where('name', $sequence)->lockForUpdate()->first();
            $next = (int) $row->next_value;
            DB::table('number_sequences')->where('name', $sequence)->update(['next_value' => $next + 1, 'updated_at' => now()]);

            return sprintf('%s-%s-%06d', $prefix, now()->format('Y'), $next);
        });
    }
}
