<?php

/*
|--------------------------------------------------------------------------
| What changed in Lumino HRM, newest first
|--------------------------------------------------------------------------
| System > Updates (Admins only) shows this list, and the newest version here
| is the version of the code on the server. After new code arrives the Admins
| see "an update is ready" until someone clicks Update system.
|
| Every change a person can see adds a line here, in plain words:
|   new       something that was not there before
|   improved  something that works or looks better
|   fixed     something that was wrong
|   removed   something that is gone
| Raise the last number for fixes (1.1.1), the middle one for features (1.2.0).
*/

return [
    [
        'version' => '1.11.0',
        'date' => '2026-12-16',
        'title' => 'See where you are signed in, and sign out after a password change',
        'changes' => [
            ['improved', 'Changing your password now signs you out on every device, this one too: you sign in again with the new password.'],
            ['new', 'Settings > Security > Where you\'re signed in: every browser and device signed in to your account, with its IP and when it was last active. Sign out any one of them, or all the others at once.'],
        ],
    ],
    [
        'version' => '1.10.0',
        'date' => '2026-12-04',
        'title' => 'Arrange the organization chart freely',
        'changes' => [
            ['new', 'Organization chart > Arrange: drag any card wherever you want and it stays there (Shift to move several, arrow keys to nudge). The layout is saved for everyone.'],
            ['improved', 'Who reports to whom changes only by drawing a line from a manager\'s bottom dot to a person\'s top dot, so moving cards never changes reporting lines.'],
            ['new', 'Auto arrange puts the chart back into a tidy tree; Undo covers moves and line changes.'],
        ],
    ],
    [
        'version' => '1.9.0',
        'date' => '2026-12-04',
        'title' => 'Salary increments, sheet editing, a clearer org chart and roles',
        'changes' => [
            ['new', 'Growth > Increments: everyone\'s increment is due every 6 months from joining (change it in Increment settings). Propose an increment with a performance rating (1-5, each with a suggested %), see attendance for the period and the sales target, then approve: the new salary starts from that month. Skip a cycle with a reason.'],
            ['new', 'The dashboard shows whose increment is due this month, overdue or coming up, and HR and Admins get a reminder email.'],
            ['new', 'Edit as sheet: edit many employees in an Excel-like grid - type, paste from Excel, fill down, undo - and save everything at once.'],
            ['new', 'Organization chart: a clear tree you can read, a department filter, and "Edit lines" to set who reports to whom by dragging one card onto another.'],
            ['new', 'Users & Roles > Roles & permissions: see and change what each role may do, and add your own roles.'],
            ['new', 'Generate password: make a password for someone who does not get emails, copy it or email it; they change it at first sign-in.'],
            ['new', 'Everyone can add their own profile photo from My profile.'],
            ['new', 'Employees can be added before they have a company email; their login is made when the email is added.'],
            ['improved', 'Staff sheet corrections: nine people added, Ireland Publishing House under Sales, reporting lines and timings corrected, dates of birth fixed (day and month were swapped for some people), and attendance rebuilt for the last four months.'],
            ['removed', 'KPIs and performance reviews (their past records are kept).'],
            ['fixed', 'Birthdays and increments no longer list people who have left, and several smaller problems found in a full check.'],
        ],
    ],
    [
        'version' => '1.8.0',
        'date' => '2026-12-04',
        'title' => 'Staff data from the HR sheet, job descriptions and sales targets',
        'changes' => [
            ['new', 'Every designation can have a job description: add or edit it on the Organization page; it shows on the employee profile and on My profile.'],
            ['new', 'Employees have a personal email (for contact only - the login stays the company email), father\'s name, marital status, IBAN and the month of their next increment.'],
            ['new', 'Sales target for sellers: a monthly amount, currency and note on the profile and in the employee form.'],
            ['improved', 'The company structure now follows the HR staff sheet: Production (Content, Social Media, SEO, Technical, Designing, Editing), Sales (UK Publishing House, Northern Star Press, Viral Advice Media, Australia), HR, IT and Accounts, with clean designations and reporting lines. Old designations nobody uses are removed.'],
            ['improved', 'Everyone\'s details from the sheet are filled in: joining date, contact, CNIC, bank, timing, salary (from December 2026) and targets. People who left are marked terminated.'],
        ],
    ],
    [
        'version' => '1.7.0',
        'date' => '2026-12-03',
        'title' => 'Easier asset hand-overs: assign, transfer and give while adding',
        'changes' => [
            ['new', 'Transfer an asset from one person to another in one step: the return (with its condition) and the new hand-over are both kept in the history.'],
            ['new', 'Give an asset to someone while adding it: "Give it to someone now" in the Add asset window.'],
            ['new', 'Give an asset from the employee profile: "Give an asset" on the Assets tab, with Return and Transfer on each asset the person holds.'],
            ['improved', 'The asset list shows who holds each asset and has Assign, Transfer and Return buttons on every row; the asset page has the same buttons at the top.'],
        ],
    ],
    [
        'version' => '1.6.0',
        'date' => '2026-12-03',
        'title' => 'Bulk edit, new organization chart and a better dark mode',
        'changes' => [
            ['new', 'Bulk edit on the Employees list: tick people (or select everyone matching the filters), choose what to change - department and designation, reports to, also reports to, shift, employment type, attendance exempt, clock in from the portal - check the old and new values, then save everyone at once.'],
            ['new', 'Birthdays this month on the dashboard, with today\'s birthdays highlighted.'],
            ['new', 'Clock in / Clock out in the top bar for people who may clock in from the portal.'],
            ['improved', 'Organization chart: drag to move, zoom with the mouse wheel, pinch or the + and - buttons, smoother movement and new person cards.'],
            ['improved', 'Assets show icons for laptops, PCs, monitors, mice, keyboards, headsets, phones and more; common asset categories are added.'],
            ['improved', 'Dark mode reworked: clearer layers, readable text and softer borders. Thinner, tidier scrollbars everywhere, and no stray scrollbar on tab rows.'],
        ],
    ],
    [
        'version' => '1.5.0',
        'date' => '2026-12-03',
        'title' => 'Two managers per person and a searchable designation list',
        'changes' => [
            ['new', 'Also reports to: a person can report to two people (for example their team head and the head of Production). Both see the person in their team, both get the leave and correction requests, and either one can approve; the first decision counts. Performance reviews stay with the first manager.'],
            ['new', 'The employee import and export have an optional Second Manager Email column. Older files still work.'],
            ['improved', 'Designation on the employee form is searchable, also finds similar names ("devloper" finds Developer), and can create a missing designation on the spot.'],
            ['improved', 'Suhaib heads Video Editing and Dua heads Design. Each Production team reports to its head and to Usman.'],
        ],
    ],
    [
        'version' => '1.4.1',
        'date' => '2026-12-03',
        'title' => 'Company teams, designations and shifts set up',
        'changes' => [
            ['improved', 'Departments are now Production, Australia, UK, Ireland, HR and IT. Production is one department again: its teams are shown by each person\'s manager (Usman heads Production; each team reports to its head).'],
            ['new', 'Designations with Junior, Sr. and Head versions: Developer, Designer, Content Writer, SEO, Video Editor, Social Media Marketing and Publisher in Production; Front Sales, Upseller, Project Manager, Vice President and Head of Sales in each sales department.'],
            ['new', 'Shifts: Production 10 AM - 7 PM, Australia 4 AM - 3 PM, UK & Ireland 1 PM - 10 PM, a 9 AM - 5:30 PM shift and a flexible work-from-home shift, each given to the right people. Attendance since the start is decided again with them.'],
        ],
    ],
    [
        'version' => '1.4.0',
        'date' => '2026-12-03',
        'title' => 'Clock in from the portal and flexible shifts',
        'changes' => [
            ['new', 'Clock in / Clock out from the portal, on the Dashboard and My Attendance, for people who cannot use the attendance machine (work from home, another office). HR turns it on per person with "Can clock in from the portal" on the employee form.'],
            ['new', 'Raw Punches shows portal punches as "Web portal" with the IP address they came from, and has a Source filter.'],
            ['new', 'Flexible shifts: tick "Flexible hours" on a shift and its people are never late; a day with the full shift length worked is present, and anything short is shown as short.'],
        ],
    ],
    [
        'version' => '1.3.1',
        'date' => '2026-12-03',
        'title' => 'Full-shift days no longer show as late, and drop-down fixes',
        'changes' => [
            ['fixed', 'Days that ended before the full-shift rule arrived still showed Late although the whole shift was worked. Update system now decides every day since attendance started again (days corrected by hand and approved payroll months are left as they are).'],
            ['improved', 'Full-shift rule: leaving up to 5 minutes short of the shift length still counts as the full shift worked.'],
            ['fixed', 'The "Rows per page" list under a table opened as a tiny box with one row. Drop-down lists near the bottom of the screen now open upwards and show every option.'],
        ],
    ],
    [
        'version' => '1.3.0',
        'date' => '2026-12-03',
        'title' => 'Sub-departments, LUM employee IDs and the full-shift rule',
        'changes' => [
            ['new', 'Sub-departments: a department can have sub-departments (for example Production › Development, Design, SEO, Content Writing, Social Media and Video Editing). Add, rename or move them under Organization. Filtering by a department includes its sub-departments.'],
            ['new', 'The company\'s departments, sub-departments and designations are set up, ready for the staff import.'],
            ['new', 'Not late when the full shift is worked: someone who works the whole shift that day is present, not late. Switch it off under Settings › Attendance › Late rule.'],
            ['improved', 'Employee IDs now use the company format LUM-045 (the number is also the person\'s user ID on the attendance machine). Existing LD- codes still work.'],
        ],
    ],
    [
        'version' => '1.2.4',
        'date' => '2026-12-03',
        'title' => 'Re-send punches works on older ZKTeco machines',
        'changes' => [
            ['fixed', 'A ZKTeco machine with older firmware refused "Re-send punches" for a date range, so the request failed. It is now asked to re-send all the punches it holds instead, and punches already stored are skipped.'],
            ['improved', 'A failed re-send request shows the code the machine answered with.'],
        ],
    ],
    [
        'version' => '1.2.3',
        'date' => '2026-12-01',
        'title' => 'No more unsaved-changes popup from just moving the mouse',
        'changes' => [
            ['fixed', 'The "You have unsaved changes" question on the employee form appeared when the mouse only passed over a menu link. It now appears only when you really leave the page.'],
        ],
    ],
    [
        'version' => '1.2.2',
        'date' => '2026-12-01',
        'title' => 'Admins can change their own email',
        'changes' => [
            ['improved', 'Admins can change their own sign-in email under Profile settings, with their current password. Everyone else still asks an Admin.'],
        ],
    ],
    [
        'version' => '1.2.1',
        'date' => '2026-12-01',
        'title' => 'Updates screen shows the versions on the live site',
        'changes' => [
            ['fixed', 'System › Updates showed version 0.0.0 and an empty "What\'s new" list on the live site, and so never offered an update. The list of versions now reaches the server with every deploy.'],
        ],
    ],
    [
        'version' => '1.2.0',
        'date' => '2026-12-01',
        'title' => 'Install Lumino HRM as an app',
        'changes' => [
            ['new', 'Install Lumino HRM as an app from Chrome or Edge: "Install app" in your account menu (or the install icon in the address bar) opens it in its own window, from the desktop, taskbar or phone home screen.'],
            ['new', 'Without the internet, opening a page shows a clear "You are offline" page that opens again by itself when the connection is back.'],
        ],
    ],
    [
        'version' => '1.1.0',
        'date' => '2026-11-27',
        'title' => 'Updates screen and first sign-in password change',
        'changes' => [
            ['new', 'System › Updates (Admins): what changed in each version, and an "Update system" button. New code still arrives by itself; changes to the database now wait for an Admin to apply them.'],
            ['new', 'Update system backs up the database first and changes nothing if the backup cannot be made. Each update is kept in the update history with its step-by-step details.'],
            ['new', 'A "New" badge on Updates in the menu when an update is waiting.'],
            ['new', 'The first Admin, made with a temporary password at installation, is asked to choose their own password at the first sign-in.'],
        ],
    ],
    [
        'version' => '1.0.6',
        'date' => '2026-11-26',
        'title' => 'Exit: resignations, clearance and final settlement',
        'changes' => [
            ['new', 'Resignations & Clearance: record a resignation or termination, approve it, and follow the clearance checklist (assets returned, access removed, dues cleared).'],
            ['new', 'My Resignation: everyone can resign from their own account and withdraw before the final approval.'],
            ['new', 'Final settlement: last salary, leave encashment and loan recovery worked out, approved and marked paid, with a settlement statement PDF.'],
            ['new', 'Experience letters as PDF, and an exit tab on the employee profile.'],
            ['improved', 'New Lumino Digital logos on the sign-in page, the dashboard banner, the favicons and the PDFs.'],
        ],
    ],
    [
        'version' => '1.0.5',
        'date' => '2026-11-26',
        'title' => 'Assets and performance reviews',
        'changes' => [
            ['new', 'Assets: the asset register with categories, assigning and returning assets, the assignment history, and import and export.'],
            ['new', 'My Assets, and an assets tab on the employee profile and the dashboard.'],
            ['new', 'Performance: KPIs per designation or person, review cycles, self and manager reviews with scoring.'],
            ['new', 'My Reviews, a reviews tab on the profile and a reviews card on the dashboard.'],
        ],
    ],
    [
        'version' => '1.0.4',
        'date' => '2026-11-26',
        'title' => 'Payroll',
        'changes' => [
            ['new', 'Salary profiles with allowances, deductions and tax, and a salary tab on the employee profile.'],
            ['new', 'Payroll runs: generate a month, check it, edit lines, approve and mark it paid. An approved month locks its attendance and leave.'],
            ['new', 'Payslip PDFs by email, My Payslips, the bank transfer sheet, the payroll summary and the tax report.'],
            ['new', 'Loans and advances with monthly instalments, and opening figures for the first month.'],
            ['improved', 'A lighter, glass look for the whole app, with smooth page changes.'],
        ],
    ],
    [
        'version' => '1.0.3',
        'date' => '2026-11-25',
        'title' => 'Leave',
        'changes' => [
            ['new', 'Leave types, leave rules and the holiday calendar.'],
            ['new', 'Apply for leave (whole or half days), My Leaves, and approval by the manager and HR, with emails.'],
            ['new', 'Leave balances with yearly allocation, carry-over, adjustments and an opening balance import.'],
            ['new', 'The company calendar with holidays, approved leave and birthdays.'],
            ['improved', 'Approved leave shows in attendance, and leave is refunded when a holiday or weekly off falls on it.'],
        ],
    ],
    [
        'version' => '1.0.2',
        'date' => '2026-11-25',
        'title' => 'Attendance',
        'changes' => [
            ['new', 'Punches from the ZKTeco machine are received and turned into attendance days, with shifts, late marks, half days and overtime.'],
            ['new', 'Daily and monthly attendance, with manual corrections and an export.'],
            ['new', 'Correction requests, approved by the manager and HR.'],
            ['new', 'Raw punches, device settings, My Attendance, attendance numbers on the dashboard and an attendance tab on the profile.'],
        ],
    ],
    [
        'version' => '1.0.1',
        'date' => '2026-11-24',
        'title' => 'Employees',
        'changes' => [
            ['new', 'The employees list with filters, tabs and a grid view.'],
            ['new', 'Add and edit employees, with a sign-in account for each person.'],
            ['new', 'The employee profile with photos and documents.'],
            ['new', 'Excel import and export of employees, the organization chart and My Profile.'],
        ],
    ],
    [
        'version' => '1.0.0',
        'date' => '2026-11-24',
        'title' => 'Foundation',
        'changes' => [
            ['new', 'Sign-in with roles (Admin, HR, Manager, Employee) and accounts that can be disabled.'],
            ['new', 'The dashboard and the sidebar menu.'],
            ['new', 'Departments and designations, the settings screen, and Users & Roles.'],
            ['new', 'The audit log: who changed what, and when.'],
            ['new', 'A database backup every night.'],
        ],
    ],
];
