<?php

namespace App\Http\Requests;

/**
 * My Profile > photo: every signed-in person may set their OWN employee photo. The file rules are the employee form's
 * (EmployeePhotoRequest); only who may ask differs: the account must be linked to an employee record.
 */
class MyPhotoRequest extends EmployeePhotoRequest
{
    public function authorize(): bool
    {
        return $this->user()?->employee_id !== null;
    }
}
