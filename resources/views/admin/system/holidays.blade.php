@extends('layouts.admin')
@section('title', __('Repayment holidays'))
@section('content')
<div class="page-head"><div><h1>{{ __('Repayment holidays') }}</h1>
<p>{{ __('Repayments falling on public holidays are moved forward by seven days, repeating if necessary. TZS 2,500 is added to loan interest for each skipped holiday. Later installments move forward to prevent overlapping dates.') }}</p>
<a href="{{ route('admin.system.settings') }}">{{ __('System Settings') }}</a></div></div>
@if($errors->any())<div class="card card-body">{{ $errors->first() }}</div>@endif
<form class="card card-body" method="POST" action="{{ route('admin.system.holidays.import') }}">
@csrf
<h2>{{ __('Add Tanzania holidays') }}</h2>
<p>{{ __('Adds fixed public holidays, Good Friday and Easter Monday. Add the officially confirmed dates for Eid al-Fitr, Eid al-Hajj, Maulid and specially declared holidays below. Existing dates are preserved.') }}</p>
<label>{{ __('Year') }}<input type="number" name="year" min="2000" max="2100" value="{{ now()->year }}" required></label>
<button class="btn btn-primary">{{ __('Add Tanzania holidays') }}</button>
</form>
<form class="card card-body" method="POST" action="{{ route('admin.system.holidays.store') }}">
@csrf
<h2>{{ __('Add or update a holiday') }}</h2>
<label>{{ __('Date') }}<input type="date" name="date" required></label>
<label>{{ __('Name') }}<input name="name" maxlength="255" required></label>
<button class="btn btn-primary">{{ __('Save holiday') }}</button>
</form>
<form class="card card-body" method="GET" action="{{ route('admin.system.holidays.index') }}">
<h2>{{ __('View expected repayments for a date') }}</h2>
<label>{{ __('Holiday or repayment date') }}<input type="date" name="date" value="{{ $selectedDate ?? '' }}" required></label>
<button class="btn btn-secondary">{{ __('View expected repayments') }}</button>
</form>
<div class="card card-body"><h2>{{ __('Holiday calendar') }}</h2>
<table><thead><tr><th>{{ __('Date') }}</th><th>{{ __('Name') }}</th><th>{{ __('Expected repayments') }}</th><th></th></tr></thead><tbody>
@foreach($holidays as $holiday)<tr><td>{{ $holiday->date->format('d M Y') }}</td><td>{{ $holiday->name }}</td><td><a class="btn btn-sm btn-secondary" href="{{ route('admin.system.holidays.index', ['date' => $holiday->date->toDateString()]) }}">{{ __('View') }}</a></td><td>
<form method="POST" action="{{ route('admin.system.holidays.destroy', $holiday) }}">@csrf @method('DELETE')<button class="btn btn-secondary">{{ __('Remove') }}</button></form>
</td></tr>@endforeach
</tbody></table></div>
@if($selectedDate)
<div class="card card-body">
    <h2>{{ __('Expected repayments for :date', ['date' => \Illuminate\Support\Carbon::parse($selectedDate)->format('d M Y')]) }}</h2>
    @if($selectedHoliday)<p>{{ __('Holiday') }}: <strong>{{ $selectedHoliday->name }}</strong></p>@endif
    <h3>{{ __('Repayments moved because of this holiday') }}</h3>
    @if($adjustments->isNotEmpty())
        <div class="table-wrap"><table>
            <thead><tr><th>{{ __('Member') }}</th><th>{{ __('Loan') }}</th><th>{{ __('Installment') }}</th><th>{{ __('Expected amount') }}</th><th>{{ __('Original due date') }}</th><th>{{ __('Rescheduled date') }}</th><th>{{ __('Holiday interest added') }}</th></tr></thead>
            <tbody>
            @foreach($adjustments as $adjustment)
                <tr>
                    <td>{{ $adjustment->loan->member->first_name }} {{ $adjustment->loan->member->last_name }}</td>
                    <td><a href="{{ route('admin.loans.show', $adjustment->loan) }}">{{ $adjustment->loan->loan_number }}</a></td>
                    <td>{{ $adjustment->installment->installment_number }}</td>
                    <td class="money">TZS {{ number_format((float) $adjustment->expected_amount, 2) }}</td>
                    <td>{{ $adjustment->original_due_date->format('d M Y') }}</td>
                    <td>{{ $adjustment->rescheduled_due_date->format('d M Y') }}</td>
                    <td class="money">TZS {{ number_format((float) $adjustment->interest_added, 2) }}</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr><th colspan="3">{{ __('Total expected repayments') }}</th><th class="money">TZS {{ number_format((float) $adjustments->sum('expected_amount'), 2) }}</th><th colspan="3"></th></tr></tfoot>
        </table></div>
    @else
        <p class="muted">{{ __('No installments have been moved for this holiday date.') }}</p>
    @endif
    <h3 style="margin-top:18px">{{ __('Currently scheduled on this date') }}</h3>
    @if($scheduledInstallments->isNotEmpty())
        <div class="table-wrap"><table>
            <thead><tr><th>{{ __('Member') }}</th><th>{{ __('Loan') }}</th><th>{{ __('Installment') }}</th><th>{{ __('Expected amount') }}</th><th>{{ __('Status') }}</th></tr></thead>
            <tbody>
            @foreach($scheduledInstallments as $installment)
                <tr>
                    <td>{{ $installment->loan->member->first_name }} {{ $installment->loan->member->last_name }}</td>
                    <td><a href="{{ route('admin.loans.show', $installment->loan) }}">{{ $installment->loan->loan_number }}</a></td>
                    <td>{{ $installment->installment_number }}</td>
                    <td class="money">TZS {{ number_format(max(0, (float) $installment->total_due - (float) $installment->total_paid - (float) $installment->interest_exemption), 2) }}</td>
                    <td>{{ __(ucwords(str_replace('_', ' ', $installment->status))) }}</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr><th colspan="3">{{ __('Total currently scheduled') }}</th><th class="money">TZS {{ number_format((float) $scheduledInstallments->sum(fn ($item) => max(0, (float) $item->total_due - (float) $item->total_paid - (float) $item->interest_exemption)), 2) }}</th><th></th></tr></tfoot>
        </table></div>
    @else
        <p class="muted">{{ __('No unpaid repayments are currently scheduled for this date.') }}</p>
    @endif
</div>
@endif
<form class="card card-body" method="POST" action="{{ route('admin.system.holidays.correct') }}">
@csrf
<h2>{{ __('Forward existing repayment schedules') }}</h2>
<p>{{ __('Select the holiday date range to correct. All later installments on affected loans may move to preserve their order. Receipts, payment dates, allocations, balances and paid statuses are preserved. Run this after adding holidays; saving settings alone does not change existing loans.') }}</p>
<label>{{ __('From') }}<input type="date" name="from" required></label>
<label>{{ __('To') }}<input type="date" name="to" required></label>
<label><input type="checkbox" name="include_paid" value="1">{{ __('Also correct paid and partially paid installment dates, including settled loans') }}</label>
<button class="btn btn-primary">{{ __('Forward schedules') }}</button>
</form>
@endsection
