<?php

namespace App\Exports;

use App\Imports\EmployeeSheet;
use App\Models\Department;
use App\Models\Designation;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;

/** Sheet 2 of EmployeeTemplateExport: what each column takes, and the departments and designations. */
final class EmployeeHelpSheet implements FromArray, WithCustomValueBinder, WithEvents, WithTitle
{
    use TextCells;

    private const FORMATS = [
        'first_name' => 'Text, up to 100 characters.',
        'last_name' => 'Text, up to 100 characters.',
        'email' => 'Company email. Optional: leave blank if not known yet (no login is made until it is added). Must not belong to another employee. Becomes the login.',
        'phone' => 'Text, up to 30 characters.',
        'dob' => 'Date as YYYY-MM-DD (DD/MM/YYYY and Excel dates are also read). At least 16 years before the joining date.',
        'gender' => 'One of the allowed values (any letter case).',
        'cnic' => '13 digits, with or without dashes (12345-1234567-1).',
        'department' => 'The name of an existing department (see the list below). For a sub-department, its own name or "Parent › Sub-department" ("Parent / Sub-department" also works).',
        'designation' => 'The name of a designation of that department (see the list below).',
        'manager_email' => 'Work email of an Active or Probation employee, or of another row in this file. Leave blank for none.',
        'second_manager_email' => 'A second manager ("Also reports to"), who can also approve leave and attendance corrections: the work email of an Active or Probation employee, or of another row in this file. Needs a Manager Email, and must be a different person. Leave blank for none.',
        'joining_date' => 'Date as YYYY-MM-DD (DD/MM/YYYY and Excel dates are also read).',
        'employment_type' => 'One of the allowed values (any letter case).',
        'status' => 'One of the allowed values. Inactive, Resigned and Terminated people get a disabled login.',
        'device_user_id' => 'The ID the attendance machine knows the person by. Up to 20 characters, unique.',
        'employee_code' => 'Leave blank: codes like LUM-001 are assigned in row order (the number is also the person\'s user ID on the machine). Only an Admin may fill it.',
        'address' => 'Text, up to 1,000 characters.',
        'emergency_name' => 'Text, up to 100 characters.',
        'emergency_phone' => 'Text, up to 30 characters.',
        'bank_name' => 'Text, up to 100 characters.',
        'account_title' => 'Text, up to 100 characters.',
        'account_number' => 'Text, up to 50 characters.',
        'personal_email' => 'Email address for contact only (not the login), up to 255 characters. Need not be unique.',
        'father_name' => 'Text, up to 100 characters.',
        'marital_status' => 'One of the allowed values (any letter case).',
        'next_increment_month' => 'The month the next increment is due, as YYYY-MM (for example 2026-07). Format the column as Text.',
        'sales_target' => 'Whole amount per month, 0 to 100,000,000, no currency sign or commas. For people who sell.',
        'sales_target_currency' => 'GBP, EUR, AUD, USD or PKR. Leave blank when there is no target.',
        'sales_target_note' => 'Text, up to 255 characters.',
        'iban' => 'Up to 34 characters: two letters, two digits, then letters or digits (spaces are removed, capitals are applied).',
    ];

    public function title(): string
    {
        return 'Help';
    }

    public function array(): array
    {
        $rows = [['Column', 'Required', 'Format', 'Allowed values']];

        foreach (EmployeeSheet::COLUMNS as $key) {
            $allowed = isset(EmployeeSheet::ENUMS[$key])
                ? implode(', ', array_map(EmployeeSheet::enumLabel(...), EmployeeSheet::enumValues($key)))
                : '';

            $rows[] = [EmployeeSheet::label($key), EmployeeSheet::isRequired($key) ? 'Required' : 'Optional', self::FORMATS[$key], $allowed];
        }

        $rows[] = [];
        $rows[] = ['Notes'];
        $rows[] = ['Keep the first row of the Employees sheet as it is. Up to 2,000 rows and 5 MB per file, .xlsx only.'];
        $rows[] = ['The example row (First Name "'.EmployeeSheet::EXAMPLE_MARKER.'") is skipped. Nothing is saved until every row is ready.'];
        $rows[] = ['No email is sent during the import. Send set-password links from the Employees list afterwards.'];
        $rows[] = [];
        $rows[] = ['Department', 'Designations (as of '.now(settings('company.timezone', config('app.timezone')))->format('Y-m-d').')'];

        $designations = Designation::query()->orderBy('name')->get(['name', 'department_id'])->groupBy('department_id');

        // A sub-department is listed as "Production › Design"; the import also takes its own name alone.
        foreach (Department::options() as $department) {
            $names = ($designations[$department['id']] ?? collect())->pluck('name')->all();
            $rows[] = [$department['name'], implode(', ', $names)];
        }

        return $rows;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $sheet->getStyle('A1:D1')->getFont()->setBold(true);
                $sheet->freezePane('A2');
                $sheet->getColumnDimension('A')->setWidth(26);
                $sheet->getColumnDimension('B')->setWidth(12);
                $sheet->getColumnDimension('C')->setWidth(90);
                $sheet->getColumnDimension('D')->setWidth(60);
            },
        ];
    }
}
