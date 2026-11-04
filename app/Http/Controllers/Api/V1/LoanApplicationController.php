<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\OnboardLoanApplicationRequest;
use App\Http\Requests\UpdateLoanApplicationRequest;
use App\Http\Resources\LoanApplicationResource;
use App\Models\LoanApplication;
use App\Services\ApplicationDetailService;
use App\Services\OnboardingService;
use Illuminate\Http\Request;

class LoanApplicationController extends ApiController
{
    public function index(Request $request)
    {
        $query = LoanApplication::with(['member', 'product', 'assignedBy', 'creator'])
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->when($request->member_id, fn ($q, $v) => $q->where('member_id', $v))
            ->when($request->boolean('reviewed_today'), fn ($q) => $q
            // ->where('assigned_credit_officer_id', $request->user()->id)
            ->whereDate('updated_at', today())->whereIn('status', ['recommended', 'approved', 'rejected']))
            ->latest();

        return LoanApplicationResource::collection($query->paginate($this->perPage($request->merge(['per_page' => $request->input('per_page', 200)]))));
    }

    public function store(OnboardLoanApplicationRequest $request, OnboardingService $service)
    {
        $application = $service->loanApplication($request->validated(), $request->user());

        return response()->json(['success' => true, 'message' => 'Loan application created.', 'data' => new LoanApplicationResource($application)], 201);
    }

    public function show(LoanApplication $loanApplication, ApplicationDetailService $detail)
    {
        return response()->json(['success' => true, 'data' => $detail->build($loanApplication)]);
    }

    public function update(UpdateLoanApplicationRequest $request, LoanApplication $loanApplication, OnboardingService $service)
    {
        $application = $service->updateLoanApplication($loanApplication, $request->validated(), $request->user());

        return response()->json(['success' => true, 'message' => 'Loan application updated.', 'data' => new LoanApplicationResource($application)]);
    }

    public function destroy(Request $request, LoanApplication $loanApplication)
    {
        abort_unless(in_array($loanApplication->status?->value ?? 'draft', [
            'draft', 'submitted', 'lo_review', 'abm_review', 'bm_review', 'credit_review', 'rejected', 'returned', 'reverted', 'cancelled',
        ], true), 409, 'Only applications that are not recommended can be deleted.');
        $force = $request->boolean('force');
        $force ? $loanApplication->forceDelete() : $loanApplication->delete();
        activity()->causedBy($request->user())->performedOn($loanApplication)->withProperties(['forced' => $force])->log($force ? 'Loan application permanently deleted' : 'Loan application deleted');

        return response()->noContent();
    }
}
