<?php

namespace App\Http\Controllers;

use App\Actions\Employees\ManageEmployeeFiles;
use App\Http\Requests\EmployeePhotoRequest;
use App\Http\Requests\MyPhotoRequest;
use App\Models\Employee;
use App\Support\EmployeeFiles;
use App\Support\PhotoNotProcessable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * My Profile: upload, replace or remove your own photo. The record is always the account's own employee_id (never one
 * from the request). Storage, re-encoding and the audit entry are the employee form's (ManageEmployeeFiles).
 */
class MyPhotoController extends Controller
{
    public function update(MyPhotoRequest $request, ManageEmployeeFiles $files): RedirectResponse
    {
        $employee = Employee::query()->findOrFail($request->user()->employee_id);
        $file = $request->file('photo');

        try {
            $files->replacePhoto($employee, $file, (string) EmployeeFiles::photoExtension($file), $request->user());
        } catch (PhotoNotProcessable) {
            throw ValidationException::withMessages(['photo' => EmployeePhotoRequest::UNPROCESSABLE_MESSAGE]);
        }

        return back()->with('success', 'Your photo is updated.');
    }

    public function destroy(Request $request, ManageEmployeeFiles $files): RedirectResponse
    {
        $employeeId = $request->user()->employee_id;
        abort_if($employeeId === null, 403);

        return $files->removePhoto(Employee::query()->findOrFail($employeeId), $request->user())
            ? back()->with('success', 'Your photo is removed.')
            : back()->with('info', 'There is no photo to remove.');
    }
}
