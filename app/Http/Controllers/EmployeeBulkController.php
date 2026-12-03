<?php

namespace App\Http\Controllers;

use App\Actions\Employees\BulkUpdateEmployees;
use App\Exceptions\AccountRuleViolation;
use App\Http\Requests\EmployeeBulkRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/**
 * Bulk edit on the employees list (employees.manage, the edit route's permission). EmployeeBulkRequest resolves the
 * people (ticked rows, or every row matching the list's filters) and the chosen changes; BulkUpdateEmployees checks and
 * saves them.
 *
 *   POST /employees/bulk/preview  preview: JSON {data: {rows, total, changing, unchanged, blocked}}; nothing is saved
 *   POST /employees/bulk          update: all or nothing, back to the list (its filters kept) with a flash
 */
class EmployeeBulkController extends Controller
{
    public function preview(EmployeeBulkRequest $request, BulkUpdateEmployees $bulk): JsonResponse
    {
        return response()->json(['data' => $bulk->preview($request->employeeIds(), $request->changes(), $request->user())]);
    }

    public function update(EmployeeBulkRequest $request, BulkUpdateEmployees $bulk): RedirectResponse
    {
        try {
            $count = $bulk->apply($request->employeeIds(), $request->changes(), $request->user());
        } catch (AccountRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($count === 0) {
            return back()->with('info', 'No change: everyone already has these values.');
        }

        $redirect = back()->with('success', $count === 1 ? '1 employee updated.' : "{$count} employees updated.");

        return $bulk->warnings() === [] ? $redirect : $redirect->with('info', implode(' ', $bulk->warnings()));
    }
}
