<?php

use App\Actions\SetUserActive;
use App\Models\Employee;
use App\Models\User;
use App\Support\Attendance\AttendanceClock;
use App\Support\Attendance\AttendanceRebuilder;
use App\Support\Audit\Audit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Data migration (1.8.0): HR's "Employee Data Management Sheet" of 2026-12-04, as the owner asked on that day.
//   - Departments: Production (with Content, Social Media, SEO, Technical, Designing and Editing under it), Sales (with
//     UK Publishing House, Northern Star Press, Viral Advice Media and Australia under it), HR, IT and Accounts. Old
//     departments are renamed where they map (UK -> UK Publishing House, Ireland -> Northern Star Press, Development ->
//     Technical, ...), so their ids, KPIs and history stay.
//   - Designations: the titles of the sheet, each with a job description. Every designation nobody holds afterwards is
//     removed (kept when a KPI still points at it), then every department left empty that is not in the list above.
//   - Each person in the sheet (matched by employee code; a code the HRM does not have is skipped and reported, as the
//     owner adds those with their company email later) gets department, designation, reports-to, also-reports-to,
//     status (Permanent = active, Probation = probation), employment type, joining date and the shift of their timing.
//     The login email is never touched. Blank cells in the sheet never clear what the HRM already has.
//   - Personal details (personal email, phone, CNIC, bank, salary...) are NOT in the repository (the file is
//     git-ignored): database/data/staff-sheet-2026-12-04.json is added to one manual upload only (the web server
//     refuses /database) and deleted once applied. Without it this migration stops with a message and simply runs
//     again after the upload.
//   - Salary: a salary profile from 2026-12-01 (basic = the sheet's salary, its allowances as components, no tax; HR
//     sets the tax of the people paid "Gross"). Skipped when December's payroll is already approved or paid.
//   - The six people the sheet lists as terminated who were still active here become Terminated (login disabled, last
//     working day left for HR to fill).
//   - Attendance from 2026-12-01 is decided again with the new shifts. One audit entry lists what was done and skipped.
// 1.9.0 (the owner's corrections of 2026-12-04, applied again by 2026_12_07_100200): the lists below are the current
// truth - Ireland Publishing House under Sales, Moeed and Haroon there, Hira a writer under Soonhan, Shaheer reporting to
// Usman, Noman on UK hours, Ujala inactive, Sami removed.
// Query builder for the data (no model events), the app's own action to disable a login. Running it again changes
// nothing new. Test databases start empty, so up() does nothing under the test runner; tests call apply() directly.
return new class extends Migration
{
    public const PAYLOAD = 'database/data/staff-sheet-2026-12-04.json';

    private const SALARY_FROM = '2026-12-01';

    /** key => [name, parent key, former names] (parents first) */
    private const DEPARTMENTS = [
        'production' => ['Production', null, []],
        'sales' => ['Sales', null, []],
        'hr' => ['HR', null, []],
        'it' => ['IT', null, []],
        'accounts' => ['Accounts', null, []],
        'content' => ['Content', 'production', ['Content Writing']],
        'social' => ['Social Media', 'production', []],
        'seo' => ['SEO', 'production', []],
        'technical' => ['Technical', 'production', ['Development']],
        'designing' => ['Designing', 'production', ['Design']],
        'editing' => ['Editing', 'production', ['Video Editing']],
        'ukph' => ['UK Publishing House', 'sales', ['UK', 'UK Sales']],
        'nsp' => ['Northern Star Press', 'sales', ['Ireland', 'UK & Ireland Sales']],
        'vam' => ['Viral Advice Media', 'sales', []],
        'au' => ['Australia', 'sales', ['Australia Sales']],
        'iph' => ['Ireland Publishing House', 'sales', []],
    ];

    /** department key => [designation => job description] */
    private const DESIGNATIONS = [
        'production' => [
            'Head of Production' => "Leads the whole Production team: Content, Social Media, SEO, Technical, Designing and Editing.\n- Plans and assigns the team's work and sets priorities and deadlines.\n- Reviews quality before work reaches clients and signs off final deliveries.\n- Leads the design work personally and guides the team heads.\n- Hires, coaches and reviews the performance of the production staff.",
        ],
        'content' => [
            'Senior Writer & Content Lead' => "Leads the Content team and writes the most important pieces.\n- Assigns writing projects, sets deadlines and reviews every draft.\n- Writes and edits books, articles and long-form content for clients.\n- Keeps tone, quality and accuracy consistent across all writers.\n- Coaches writers and reports progress to the Head of Production.",
            'Head of Writing' => "Runs day-to-day writing for client projects.\n- Plans and writes books, scripts and long-form content.\n- Edits and proofreads writers' drafts before review.\n- Keeps briefs, outlines and style guides up to date.\n- Reports to the Content Lead.",
            'Sr. Creative Writer' => "Writes creative content with little supervision.\n- Writes books, stories, blogs and scripts from client briefs.\n- Researches topics and builds outlines and chapters.\n- Revises drafts on feedback and meets deadlines.\n- Helps newer writers with style and structure.",
            'Content Writer' => "Writes content for client projects.\n- Writes chapters, blogs, web copy and other content from briefs.\n- Researches topics and checks facts.\n- Revises drafts on the editor's feedback.\n- Delivers on time and to the agreed style.",
            'Sr. Ebook Editor' => "Edits ebooks and manuscripts to publishing standard.\n- Line-edits and copy-edits manuscripts for clarity, grammar and flow.\n- Checks consistency of facts, names and style across a book.\n- Works with writers on revisions and approves final text.\n- Prepares the final manuscript for formatting and publishing.",
            'Publisher & Formatter' => "Formats and publishes books for clients.\n- Formats manuscripts for print and ebook (KDP, IngramSpark and others).\n- Sets up interiors, covers, metadata and ISBNs.\n- Uploads and publishes titles and fixes platform rejections.\n- Keeps a record of each published title and its accounts.",
        ],
        'social' => [
            'Social Media Manager' => "Runs clients' social media accounts.\n- Plans monthly content calendars for each client.\n- Writes captions, schedules posts and manages the accounts.\n- Replies to comments and messages and grows engagement.\n- Reports results and suggests improvements.",
            'Jr. Social Media Manager' => "Supports the Social Media Managers.\n- Schedules and publishes posts on clients' accounts.\n- Drafts captions and finds content ideas and trends.\n- Monitors comments and messages.\n- Prepares simple performance reports.",
            'Creative Strategist' => "Shapes the creative direction of campaigns.\n- Builds campaign ideas, content concepts and brand angles.\n- Writes creative briefs for designers, editors and writers.\n- Studies audiences, trends and competitors.\n- Reviews creative work against the strategy.",
            'Digital Marketing Executive' => "Runs digital marketing activity.\n- Sets up and manages paid ads and promotions.\n- Supports social media, email and online campaigns.\n- Tracks results, budgets and leads.\n- Reports what works and suggests changes.",
        ],
        'seo' => [
            'SEO Lead' => "Leads the SEO team and SEO strategy.\n- Plans SEO for company and client websites.\n- Assigns and reviews the work of the SEO team.\n- Tracks rankings, traffic and technical health and reports results.\n- Reports to the Head of Production.",
            'SEO Specialist' => "Improves search rankings of websites.\n- Does keyword research and on-page optimisation.\n- Fixes technical SEO issues and builds quality links.\n- Tracks rankings and traffic.\n- Reports to the SEO Lead.",
            'SEO Content Writer' => "Writes content that ranks.\n- Writes blogs, landing pages and articles around target keywords.\n- Optimises titles, headings and meta descriptions.\n- Updates older content to keep it current.\n- Reports to the SEO Lead.",
            'Jr. SEO Executive' => "Supports the SEO team.\n- Helps with keyword research and on-page updates.\n- Builds citations and links under guidance.\n- Collects ranking and traffic data for reports.\n- Reports to the SEO Lead.",
        ],
        'technical' => [
            'Senior Web Developer' => "Leads web development.\n- Builds and maintains company and client websites and internal systems.\n- Designs the technical approach and reviews code.\n- Looks after hosting, security, backups and performance.\n- Guides the Web Developers.",
            'Web Developer' => "Builds and maintains websites.\n- Develops pages and features from designs.\n- Fixes bugs and keeps sites fast and secure.\n- Updates content and plugins on client sites.\n- Reports to the Senior Web Developer.",
        ],
        'designing' => [
            'Graphic Designer' => "Designs visuals for clients and the company.\n- Designs book covers, social media posts, ads and brand material.\n- Turns briefs into designs and revises them on feedback.\n- Prepares print- and web-ready files.\n- Reports to the Head of Production.",
        ],
        'editing' => [
            'Video Editor' => "Edits video for clients and the company.\n- Edits book trailers, reels, ads and social media videos.\n- Adds motion graphics, sound and captions.\n- Revises edits on feedback and exports for each platform.\n- Reports to the Head of Production.",
            'Jr. Video Editor' => "Supports video editing.\n- Edits short videos and reels under guidance.\n- Prepares footage, captions and sound.\n- Revises edits on feedback.\n- Reports to the Head of Production.",
        ],
        'hr' => [
            'HR Manager' => "Runs HR for the company.\n- Hiring, onboarding, offer letters and employee records.\n- Attendance, leave and payroll inputs; keeps the HRM up to date.\n- Policies, employee relations and exits.\n- Supports managers with performance reviews.",
        ],
        'it' => [
            'IT Manager' => "Runs the company's IT.\n- Looks after computers, network, internet and the attendance machine.\n- Sets up accounts, email and access for joiners and removes them for leavers.\n- Keeps systems secure and backed up.\n- Buys and tracks IT assets.",
        ],
        'accounts' => [
            'Accountant' => "Keeps the company's accounts.\n- Records income, expenses and bank transactions.\n- Prepares payroll payments and vendor payments.\n- Reconciles accounts and prepares monthly reports.\n- Handles tax filings and records.",
        ],
        'ukph' => [
            'Upsell Executive' => "Leads upselling for UK Publishing House.\n- Sells further services to existing clients.\n- Manages the unit's sales team and their targets.\n- Keeps client relationships and closes high-value deals.\n- Reports monthly sales against target.",
            'Project Manager' => "Manages client projects after the sale.\n- Is the client's main contact from start to delivery.\n- Coordinates writers, designers and publishers and tracks deadlines.\n- Collects approvals and payments and upsells where it fits.\n- Keeps the client happy until delivery.",
            'Front Sales' => "Closes new clients.\n- Handles leads by phone, chat and email.\n- Explains services, sends proposals and closes deals.\n- Meets the monthly sales target.\n- Hands closed clients to a Project Manager.",
            'Sales Executive' => "Supports sales.\n- Follows up leads and books calls.\n- Sends quotes and information to prospects.\n- Keeps the lead records up to date.\n- Helps the sellers close deals.",
        ],
        'nsp' => [
            'AVP - Upsell' => "Leads upselling for Northern Star Press.\n- Sells further services to existing clients.\n- Leads the unit's Project Managers.\n- Closes high-value deals and meets the monthly target.\n- Reports sales results to management.",
            'AVP - Front Sales' => "Leads front sales for Northern Star Press.\n- Closes new clients and high-value deals.\n- Guides sellers on leads, pitches and follow-ups.\n- Meets the monthly sales target.\n- Reports sales results to management.",
            'Project Manager' => "Manages client projects after the sale.\n- Is the client's main contact from start to delivery.\n- Coordinates writers, designers and publishers and tracks deadlines.\n- Collects approvals and payments and upsells where it fits.\n- Keeps the client happy until delivery.",
        ],
        'vam' => [
            'Business Development Representative (BDR)' => "Finds new business for Viral Advice Media.\n- Researches and contacts potential clients (outbound).\n- Qualifies leads and books meetings for the closers.\n- Keeps the lead records up to date.\n- Meets the monthly target.",
            'Sales Development Representative (SDR)' => "Works inbound leads for Viral Advice Media.\n- Responds to new leads quickly by phone, chat and email.\n- Qualifies leads and books calls for the closers.\n- Keeps the lead records up to date.\n- Meets the monthly target.",
        ],
        'iph' => [
            'Senior Sales Manager' => "Leads Ireland Publishing House (the Ireland market).\n- Closes new and existing client deals for the Ireland brand.\n- Leads and coaches the unit's front sellers.\n- Meets the unit's monthly sales target (EUR).\n- Reports sales results to management.",
            'Front Sales' => "Closes new clients for Ireland Publishing House.\n- Handles leads by phone, chat and email.\n- Explains services, sends proposals and closes deals.\n- Meets the monthly sales target (EUR).\n- Reports to the unit head.",
        ],
        'au' => [
            'Vice President' => "Leads the Australia sales unit.\n- Sets the unit's targets and leads its sellers and Project Managers.\n- Closes high-value deals.\n- Coaches the team and reviews their pipelines.\n- Reports sales results to management.",
            'Upseller' => "Sells further services to existing clients.\n- Reviews client accounts for upsell chances.\n- Pitches and closes additional services.\n- Meets the monthly target.\n- Reports to the Vice President.",
            'Front Sales' => "Closes new clients.\n- Handles leads by phone, chat and email.\n- Explains services, sends proposals and closes deals.\n- Meets the monthly sales target.\n- Hands closed clients to a Project Manager.",
            'Project Manager' => "Manages client projects after the sale.\n- Is the client's main contact from start to delivery.\n- Coordinates writers, designers and publishers and tracks deadlines.\n- Collects approvals and payments and upsells where it fits.\n- Keeps the client happy until delivery.",
            'Sales Development Representative (SDR)' => "Works inbound leads for the Australia unit.\n- Responds to new leads quickly by phone, chat and email.\n- Qualifies leads and books calls for the closers.\n- Keeps the lead records up to date.\n- Meets the monthly target.",
        ],
    ];

    /** key => [name, start, end, flexible]; existing shifts are found by name and left as they are */
    private const SHIFTS = [
        'production' => ['Production', '10:00', '19:00', false],
        'uk' => ['UK & Ireland', '13:00', '22:00', false],
        'wfh' => ['Work from home (flexible 9 hours)', '09:00', '18:00', true],
        '9-6' => ['9 AM - 6 PM', '09:00', '18:00', false],
        '9-2' => ['9 AM - 2 PM', '09:00', '14:00', false],
        '5-10pm' => ['5 PM - 10 PM', '17:00', '22:00', false],
        '6-3' => ['6 AM - 3 PM', '06:00', '15:00', false],
        '5-2' => ['5 AM - 2 PM', '05:00', '14:00', false],
    ];

    /**
     * [code, department, designation, reports to, also reports to, shift (null = keep), remote, status, employment type]
     * Status null keeps the stored one (a leaver already gone).
     */
    private const PEOPLE = [
        // Production
        ['LUM-039', 'production', 'Head of Production', null, null, 'production', false, 'active', 'full_time'],
        ['LUM-041', 'content', 'Senior Writer & Content Lead', 'LUM-039', null, 'production', false, 'active', 'full_time'],
        ['LUM-008', 'content', 'Head of Writing', 'LUM-041', 'LUM-039', 'production', false, 'active', 'full_time'],
        ['LUM-018', 'content', 'Sr. Creative Writer', 'LUM-041', 'LUM-039', 'production', false, 'active', 'full_time'],
        ['LUM-085', 'content', 'Content Writer', 'LUM-041', 'LUM-039', 'production', false, 'probation', 'full_time'],
        ['LUM-103', 'content', 'Sr. Ebook Editor', 'LUM-041', 'LUM-039', 'production', false, 'probation', 'full_time'],
        ['LUM-066', 'content', 'Publisher & Formatter', 'LUM-039', null, 'production', false, 'active', 'full_time'],
        ['LUM-026', 'social', 'Social Media Manager', 'LUM-039', null, '9-2', false, 'active', 'full_time'],
        ['LUM-037', 'social', 'Social Media Manager', 'LUM-039', null, 'production', false, 'active', 'full_time'],
        ['LUM-067', 'social', 'Social Media Manager', 'LUM-039', null, 'wfh', true, 'probation', 'full_time'],
        ['LUM-081', 'social', 'Social Media Manager', 'LUM-039', null, 'production', false, 'probation', 'full_time'],
        ['LUM-074', 'social', 'Creative Strategist', 'LUM-039', null, 'production', false, 'active', 'full_time'],
        ['LUM-063', 'social', 'Jr. Social Media Manager', 'LUM-039', null, 'production', false, 'active', 'full_time'],
        ['LUM-087', 'social', 'Digital Marketing Executive', 'LUM-039', null, 'production', false, 'probation', 'part_time'],
        ['LUM-027', 'seo', 'SEO Lead', 'LUM-039', null, 'production', false, 'active', 'full_time'],
        ['LUM-091', 'seo', 'SEO Specialist', 'LUM-027', 'LUM-039', 'production', false, 'probation', 'full_time'],
        ['LUM-059', 'seo', 'SEO Content Writer', 'LUM-027', 'LUM-039', 'production', false, 'probation', 'full_time'],
        ['LUM-034', 'seo', 'Jr. SEO Executive', 'LUM-027', 'LUM-039', 'production', false, 'active', 'full_time'],
        ['LUM-045', 'technical', 'Senior Web Developer', 'LUM-039', null, 'production', false, 'active', 'full_time'],
        ['LUM-005', 'technical', 'Web Developer', 'LUM-045', 'LUM-039', 'production', false, 'active', 'full_time'],
        ['LUM-038', 'designing', 'Graphic Designer', 'LUM-039', null, 'production', false, 'active', 'full_time'],
        ['LUM-058', 'designing', 'Graphic Designer', 'LUM-039', null, 'production', false, 'active', 'full_time'],
        ['LUM-077', 'designing', 'Graphic Designer', 'LUM-039', null, 'production', false, 'probation', 'full_time'],
        ['LUM-105', 'content', 'Content Writer', 'LUM-041', 'LUM-039', 'wfh', true, 'probation', 'full_time'],
        ['LUM-062', 'editing', 'Video Editor', 'LUM-039', null, 'production', false, 'active', 'full_time'],
        ['LUM-068', 'editing', 'Jr. Video Editor', 'LUM-039', null, 'production', false, 'probation', 'full_time'],
        // HR, IT, Accounts
        ['LUM-010', 'hr', 'HR Manager', null, null, '9-6', false, 'active', 'full_time'],
        ['LUM-093', 'it', 'IT Manager', null, null, 'production', false, 'probation', 'full_time'],
        ['LUM-084', 'accounts', 'Accountant', null, null, '5-10pm', false, 'probation', 'full_time'],
        // Sales: UK Publishing House
        ['LUM-003', 'ukph', 'Upsell Executive', null, null, 'uk', false, 'active', 'full_time'],
        ['LUM-004', 'ukph', 'Project Manager', 'LUM-003', null, 'uk', false, 'active', 'full_time'],
        ['LUM-035', 'ukph', 'Project Manager', 'LUM-003', null, 'uk', false, 'active', 'full_time'],
        ['LUM-089', 'ukph', 'Project Manager', 'LUM-003', null, 'uk', false, 'probation', 'full_time'],
        ['LUM-092', 'ukph', 'Project Manager', 'LUM-003', null, 'uk', false, 'probation', 'full_time'],
        ['LUM-086', 'ukph', 'Front Sales', 'LUM-003', null, 'uk', false, 'probation', 'full_time'],
        ['LUM-094', 'ukph', 'Front Sales', 'LUM-003', null, 'uk', false, 'probation', 'full_time'],
        ['LUM-090', 'ukph', 'Sales Executive', 'LUM-003', null, 'uk', false, 'probation', 'full_time'],
        // Sales: Northern Star Press
        ['LUM-079', 'nsp', 'AVP - Upsell', null, null, 'uk', false, 'probation', 'full_time'],
        ['LUM-080', 'nsp', 'AVP - Front Sales', null, null, 'uk', false, 'probation', 'full_time'],
        ['LUM-095', 'nsp', 'Project Manager', 'LUM-079', null, 'uk', false, 'probation', 'full_time'],
        // Sales: Ireland Publishing House (1.9.0: Moeed runs the Ireland market, Haroon under him)
        ['LUM-031', 'iph', 'Senior Sales Manager', null, null, 'uk', false, 'active', 'full_time'],
        ['LUM-099', 'iph', 'Front Sales', 'LUM-031', null, 'uk', false, 'probation', 'full_time'],
        // Sales: Viral Advice Media (1.9.0: Noman works UK hours; Ujala is inactive, so her shift is kept)
        ['LUM-070', 'vam', 'Business Development Representative (BDR)', null, null, 'uk', false, 'probation', 'full_time'],
        ['LUM-071', 'vam', 'Sales Development Representative (SDR)', null, null, null, false, 'inactive', 'full_time'],
        // Sales: Australia
        ['LUM-088', 'au', 'Vice President', null, null, '5-2', false, 'probation', 'full_time'],
        ['LUM-060', 'au', 'Upseller', 'LUM-088', null, '6-3', false, 'active', 'full_time'],
        ['LUM-096', 'au', 'Front Sales', 'LUM-088', null, '5-2', false, 'probation', 'full_time'],
        ['LUM-106', 'au', 'Front Sales', 'LUM-088', null, '5-2', false, 'probation', 'full_time'],
        ['LUM-104', 'au', 'Project Manager', 'LUM-088', null, '6-3', false, 'probation', 'full_time'],
        ['LUM-107', 'au', 'Project Manager', 'LUM-088', null, '5-2', false, 'probation', 'full_time'],
        // Leavers (the sheet's terminated tab): placed by their last role, no shift change
        ['LUM-029', 'editing', 'Video Editor', 'LUM-039', null, null, false, 'terminated', 'part_time'],
        ['LUM-055', 'ukph', 'Front Sales', 'LUM-003', null, null, false, 'terminated', 'full_time'],
        ['LUM-076', 'au', 'Vice President', null, null, null, false, 'terminated', 'full_time'],
        ['LUM-097', 'au', 'Project Manager', 'LUM-088', null, null, false, 'terminated', 'full_time'],
        ['LUM-101', 'au', 'Sales Development Representative (SDR)', 'LUM-088', null, null, false, 'terminated', 'full_time'],
        ['LUM-072', 'au', 'Project Manager', 'LUM-088', null, null, false, null, 'full_time'],
    ];

    /** department key => head's code */
    private const HEADS = [
        'production' => 'LUM-039', 'content' => 'LUM-041', 'seo' => 'LUM-027', 'technical' => 'LUM-045',
        'hr' => 'LUM-010', 'it' => 'LUM-093', 'accounts' => 'LUM-084', 'ukph' => 'LUM-003', 'nsp' => 'LUM-079',
        'au' => 'LUM-088', 'iph' => 'LUM-031',
    ];

    /** @var array<string, list<string>> */
    private array $report = [];

    /** @var array<string, int> department key => id */
    private array $departments = [];

    /** @var array<string, array<string, int>> department key => designation => id */
    private array $designations = [];

    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $this->apply($this->payload());
        $this->rebuildAttendance();

        // Personal data has no reason to stay on disk once it is in the database.
        @unlink(base_path(self::PAYLOAD));
    }

    public function down(): void
    {
        // Intentionally empty: the company's data stays.
    }

    /** @return array<string, array<string, mixed>> code => personal details */
    public function payload(): array
    {
        $path = base_path(self::PAYLOAD);

        if (! is_file($path)) {
            // A developer's copy has nobody from the sheet: the structure alone is enough there.
            if (! app()->isProduction()) {
                return [];
            }

            throw new RuntimeException('The staff sheet data file is missing: '.self::PAYLOAD.'. Upload it, then update again.');
        }

        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, array<string, mixed>>  $details  code => personal details (see payload())
     * @return array<string, list<string>> what was done and skipped (also written to the audit log)
     */
    public function apply(array $details): array
    {
        $this->report = [];
        $leavers = [];

        DB::transaction(function () use ($details, &$leavers): void {
            $this->departments = [];
            $this->designations = [];
            foreach (self::DEPARTMENTS as $key => [$name, $parent, $former]) {
                $this->departments[$key] = $this->department($name, $parent === null ? null : $this->departmentId($parent), $former);
            }

            foreach (self::DESIGNATIONS as $key => $titles) {
                foreach ($titles as $title => $description) {
                    $this->designations[$key][$title] = $this->designation($this->departmentId($key), $title, $description);
                }
            }

            $shifts = [];
            foreach (self::SHIFTS as $key => $shift) {
                $shifts[$key] = $this->shift(...$shift);
            }

            $ids = DB::table('employees')->whereIn('employee_code', array_column(self::PEOPLE, 0))->pluck('id', 'employee_code')->all();
            $salaryLocked = DB::table('payroll_runs')->where('month', substr(self::SALARY_FROM, 0, 7))
                ->whereIn('status', ['approved', 'paid'])->exists();

            foreach (self::PEOPLE as [$code, $department, $title, , , $shift, $remote, $status, $type]) {
                $id = $ids[$code] ?? null;

                if ($id === null) {
                    $this->report['not_in_hrm'][] = $code;

                    continue;
                }

                $row = DB::table('employees')->where('id', $id)->first();
                $values = [
                    'department_id' => $this->departments[$department],
                    'designation_id' => $this->designations[$department][$title],
                    'employment_type' => $type,
                ];

                if ($shift !== null) {
                    $values['shift_id'] = $shifts[$shift];
                }

                if ($remote) {
                    $values['portal_punch'] = true;
                }

                $gone = in_array($row->status, ['inactive', 'resigned', 'terminated'], true);
                if ($status === 'terminated') {
                    if (! $gone) {
                        $leavers[] = (int) $id;
                    }
                } elseif ($status !== null && $gone && $status !== $row->status) {
                    // Left in the HRM but active in the sheet: bringing someone back also needs their login, so HR does it.
                    $this->report['left_in_hrm_but_active_in_sheet'][] = $code;
                } elseif ($status !== null) {
                    $values['status'] = $status;
                }

                $values += $this->personal($code, $row, $details[$code] ?? []);
                $this->updateEmployee((int) $id, $values);
                $this->contact((int) $id, $details[$code] ?? []);
                $this->bank((int) $id, $details[$code] ?? []);

                if (isset($details[$code]['salary'])) {
                    if ($salaryLocked) {
                        $this->report['salary_skipped_payroll_locked'][] = $code;
                    } else {
                        $this->salary((int) $id, $details[$code]['salary']);
                    }
                }

                $this->report['updated'][] = $code;
            }

            // Reports-to once everyone is placed; a manager the HRM does not have leaves the field as it is.
            foreach (self::PEOPLE as [$code, , , $manager, $second]) {
                if (! isset($ids[$code])) {
                    continue;
                }

                $values = [];
                foreach (['manager_id' => $manager, 'second_manager_id' => $second] as $column => $managerCode) {
                    if ($managerCode === null) {
                        $values[$column] = null;
                    } elseif (isset($ids[$managerCode])) {
                        $values[$column] = (int) $ids[$managerCode];
                    } else {
                        $this->report['manager_missing'][] = "{$code} -> {$managerCode}";
                    }
                }

                $this->updateEmployee((int) $ids[$code], $values);
            }

            foreach (self::HEADS as $key => $code) {
                DB::table('departments')->where('id', $this->departments[$key])->update(['head_employee_id' => $ids[$code] ?? null]);
            }

            $this->removeUnused(array_values($this->departments));
            $this->terminate($leavers);
        });

        $active = DB::table('employees')->whereIn('status', ['active', 'probation'])
            ->whereNotIn('employee_code', array_column(self::PEOPLE, 0))->orderBy('employee_code')->pluck('employee_code')->all();
        if ($active !== []) {
            $this->report['active_not_in_sheet'] = array_values(array_map('strval', $active));
        }

        Audit::tryRecord('employees', 'HR staff sheet applied (1.8.0)', null, ['report' => $this->report]);
        Log::info('HR staff sheet applied', $this->report);

        return $this->report;
    }

    /** The id of the department placed under $key in this run. */
    private function departmentId(string $key): int
    {
        return $this->departments[$key] ?? throw new LogicException("Department [{$key}] is not placed yet.");
    }

    /**
     * Personal columns from the sheet. A blank cell keeps what is stored; a CNIC another person already has is skipped.
     *
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function personal(string $code, stdClass $row, array $d): array
    {
        $values = [];
        foreach (['personal_email', 'father_name', 'marital_status', 'phone', 'dob', 'gender', 'joining_date', 'next_increment_month'] as $column) {
            if (($d[$column] ?? null) !== null && $d[$column] !== '') {
                $values[$column] = $d[$column];
            }
        }

        if (array_key_exists('sales_target', $d)) {
            $values['sales_target'] = $d['sales_target'];
            $values['sales_target_currency'] = $d['sales_target_currency'] ?? null;
            $values['sales_target_note'] = $d['sales_target_note'] ?? null;
        }

        if (($d['cnic'] ?? null) !== null) {
            $taken = DB::table('employees')->where('cnic', $d['cnic'])->where('id', '!=', $row->id)->value('employee_code');
            if ($taken === null) {
                $values['cnic'] = $d['cnic'];
            } else {
                $this->report['cnic_skipped_taken'][] = "{$code} (already on {$taken})";
            }
        }

        // A one-word name in the HRM ("Fabiha" + "-") takes the full name from the sheet; other names are kept.
        $parts = preg_split('/\s+/', trim((string) ($d['name'] ?? ''))) ?: [];
        if (count($parts) >= 2 && in_array(trim((string) $row->last_name), ['', '-'], true)
            && mb_strtolower($parts[0]) === mb_strtolower(trim((string) $row->first_name))) {
            $values['last_name'] = implode(' ', array_slice($parts, 1));
        }

        if (isset($values['joining_date']) && $row->last_working_day !== null && $values['joining_date'] > $row->last_working_day) {
            unset($values['joining_date']);
        }

        return $values;
    }

    /** @param  array<string, mixed>  $d */
    private function contact(int $employeeId, array $d): void
    {
        $values = array_filter([
            'address' => $d['address'] ?? null,
            'emergency_phone' => $d['emergency_phone'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $this->upsertSatellite('employee_contacts', $employeeId, $values);
    }

    /** @param  array<string, mixed>  $d */
    private function bank(int $employeeId, array $d): void
    {
        $values = array_filter([
            'bank_name' => $d['bank_name'] ?? null,
            'account_title' => $d['account_title'] ?? null,
            'account_number' => $d['account_number'] ?? null,
            'iban' => $d['iban'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $this->upsertSatellite('employee_bank_accounts', $employeeId, $values);
    }

    /** @param  array<string, string>  $values */
    private function upsertSatellite(string $table, int $employeeId, array $values): void
    {
        if ($values === []) {
            return;
        }

        $row = DB::table($table)->where('employee_id', $employeeId)->first();

        if ($row === null) {
            DB::table($table)->insert($values + ['employee_id' => $employeeId, 'created_at' => now(), 'updated_at' => now()]);

            return;
        }

        $changed = array_filter($values, fn ($v, $k) => (string) $row->{$k} !== (string) $v, ARRAY_FILTER_USE_BOTH);
        if ($changed !== []) {
            DB::table($table)->where('id', $row->id)->update($changed + ['updated_at' => now()]);
        }
    }

    /**
     * The salary profile from SALARY_FROM: basic and allowances in paisa, no tax. One already on that day is replaced
     * (with its components); earlier ones stay as history. A profile dated later is left alone.
     *
     * @param  array{basic: int, allowances: list<array{0: string, 1: int}>, type: string, note: string|null}  $s
     */
    private function salary(int $employeeId, array $s): void
    {
        if (DB::table('salary_profiles')->where('employee_id', $employeeId)->where('effective_from', '>', self::SALARY_FROM)->exists()) {
            $this->report['salary_skipped_later_profile'][] = (string) DB::table('employees')->where('id', $employeeId)->value('employee_code');

            return;
        }

        $note = $s['type'] === 'gross'
            ? 'HR staff sheet: Gross salary - set the tax.'
            : 'HR staff sheet: Net salary.';
        if ($s['note'] !== null) {
            $note .= ' '.$s['note'];
        }

        $values = [
            'basic' => $s['basic'] * 100,
            'tax_mode' => 'none',
            'tax_value' => 0,
            'tax_base' => null,
            'note' => mb_substr($note, 0, 255),
            'updated_at' => now(),
        ];

        $id = DB::table('salary_profiles')->where('employee_id', $employeeId)->where('effective_from', self::SALARY_FROM)->value('id');

        if ($id === null) {
            $id = DB::table('salary_profiles')->insertGetId($values + [
                'employee_id' => $employeeId, 'effective_from' => self::SALARY_FROM, 'created_at' => now(),
            ]);
        } else {
            DB::table('salary_profiles')->where('id', $id)->update($values);
            DB::table('salary_components')->where('salary_profile_id', $id)->delete();
        }

        foreach ($s['allowances'] as $i => [$name, $amount]) {
            DB::table('salary_components')->insert([
                'salary_profile_id' => $id, 'name' => $name, 'type' => 'allowance', 'amount' => $amount * 100,
                'is_taxable' => false, 'sort_order' => $i, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * Status terminated (last working day left blank for HR), login disabled through the app's own action.
     *
     * @param  list<int>  $ids
     */
    private function terminate(array $ids): void
    {
        foreach ($ids as $id) {
            $employee = Employee::query()->whereKey($id)->firstOrFail();
            $old = $employee->status;
            DB::table('employees')->where('id', $id)->update(['status' => 'terminated', 'updated_at' => now()]);

            $account = User::query()->where('employee_id', $id)->first();
            if ($account !== null && $account->is_active) {
                try {
                    app(SetUserActive::class)->handle($account, false);
                } catch (Throwable $e) {
                    $this->report['login_not_disabled'][] = $employee->employee_code.': '.$e->getMessage();
                }
            }

            Audit::tryRecord('employees', 'Employee status changed', $employee, [
                'old' => ['status' => $old, 'last_working_day' => null],
                'attributes' => ['status' => 'terminated', 'last_working_day' => null],
            ]);
            $this->report['terminated'][] = $employee->employee_code;
        }
    }

    /**
     * Writes only the columns that differ (updated_at only then), so a second run changes nothing.
     *
     * @param  array<string, mixed>  $values
     */
    private function updateEmployee(int $id, array $values): void
    {
        if ($values === []) {
            return;
        }

        $row = (array) DB::table('employees')->where('id', $id)->first(array_keys($values));
        $changed = array_filter($values, fn ($v, $k) => ($row[$k] === null ? null : (string) $row[$k]) !== ($v === null ? null : (string) (is_bool($v) ? (int) $v : $v)), ARRAY_FILTER_USE_BOTH);

        if ($changed !== []) {
            DB::table('employees')->where('id', $id)->update($changed + ['updated_at' => now()]);
        }
    }

    /**
     * The id of the department called $name under $parentId: found by name, else by a former name (renamed, id kept),
     * else created. A department moved under a parent loses its own sub-departments to the top level (one level only).
     *
     * @param  list<string>  $former
     */
    private function department(string $name, ?int $parentId, array $former): int
    {
        $id = DB::table('departments')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id');

        foreach ($id === null ? $former : [] as $old) {
            $id = DB::table('departments')->whereRaw('LOWER(name) = ?', [mb_strtolower($old)])->value('id');
            if ($id !== null) {
                DB::table('departments')->where('id', $id)->update(['name' => $name, 'updated_at' => now()]);
                break;
            }
        }

        if ($id === null) {
            return (int) DB::table('departments')->insertGetId(['name' => $name, 'parent_id' => $parentId, 'created_at' => now(), 'updated_at' => now()]);
        }

        $id = (int) $id;
        // A former name still standing beside the new one: its people and designations move here.
        foreach ($former as $old) {
            $other = DB::table('departments')->whereRaw('LOWER(name) = ?', [mb_strtolower($old)])->value('id');
            if ($other !== null && (int) $other !== $id) {
                $this->moveDepartment((int) $other, $id);
            }
        }

        if ($parentId !== null) {
            DB::table('departments')->where('parent_id', $id)->update(['parent_id' => null, 'updated_at' => now()]);
        }

        DB::table('departments')->where('id', $id)->where(fn ($q) => $parentId === null ? $q->whereNotNull('parent_id') : $q->whereNull('parent_id')->orWhere('parent_id', '!=', $parentId))
            ->update(['parent_id' => $parentId, 'updated_at' => now()]);

        return $id;
    }

    /** People of $from move to $to, keeping their designation name (created in $to when missing). */
    private function moveDepartment(int $from, int $to): void
    {
        foreach (DB::table('employees')->where('department_id', $from)->get(['id', 'designation_id']) as $person) {
            $name = (string) DB::table('designations')->where('id', $person->designation_id)->value('name');
            DB::table('employees')->where('id', $person->id)->update([
                'department_id' => $to, 'designation_id' => $this->designation($to, $name, null), 'updated_at' => now(),
            ]);
        }
    }

    /** The id of the designation in the department, created when missing; its job description is set when given. */
    private function designation(int $departmentId, string $name, ?string $description): int
    {
        $row = DB::table('designations')->where('department_id', $departmentId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first(['id', 'name', 'job_description']);

        if ($row === null) {
            return (int) DB::table('designations')->insertGetId([
                'department_id' => $departmentId, 'name' => $name, 'job_description' => $description,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        if ($description !== null && ($row->job_description !== $description || $row->name !== $name)) {
            DB::table('designations')->where('id', $row->id)->update(['name' => $name, 'job_description' => $description, 'updated_at' => now()]);
        }

        return (int) $row->id;
    }

    private function shift(string $name, string $start, string $end, bool $flexible): int
    {
        $id = DB::table('shifts')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id');

        if ($id !== null) {
            return (int) $id;
        }

        $default = DB::table('shifts')->where('is_default', true)->first(['grace_minutes', 'half_day_hours', 'weekly_offs']);

        return (int) DB::table('shifts')->insertGetId([
            'name' => $name,
            'start_time' => $start,
            'end_time' => $end,
            'is_flexible' => $flexible,
            'grace_minutes' => $default->grace_minutes ?? 15,
            'half_day_hours' => $default->half_day_hours ?? 4,
            'weekly_offs' => $default->weekly_offs ?? json_encode(['saturday', 'sunday']),
            'is_default' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Every designation nobody holds and the sheet does not list, then every department that is not in the list and is
     * left with nobody, no sub-department and no designation. Something still pointing at a row (a KPI) keeps it.
     *
     * @param  list<int>  $keepDepartments
     */
    private function removeUnused(array $keepDepartments): void
    {
        $keep = [];
        foreach (self::DESIGNATIONS as $key => $titles) {
            foreach (array_keys($titles) as $title) {
                $keep[] = $key.'|'.mb_strtolower($title);
            }
        }
        $deptKey = []; // department id => key
        foreach (self::DEPARTMENTS as $key => [$name]) {
            $deptKey[(int) DB::table('departments')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id')] = $key;
        }

        $unused = DB::table('designations')->whereNotIn('id', DB::table('employees')->select('designation_id'))->get(['id', 'name', 'department_id']);
        foreach ($unused as $designation) {
            $key = $deptKey[(int) $designation->department_id] ?? null;
            if ($key === null || ! in_array($key.'|'.mb_strtolower((string) $designation->name), $keep, true)) {
                if (! $this->tryDelete('designations', (int) $designation->id)) {
                    $this->report['designation_kept_in_use'][] = (string) $designation->name;
                }
            }
        }

        foreach (DB::table('departments')->whereNotIn('id', $keepDepartments)->orderByDesc('parent_id')->get(['id', 'name']) as $department) {
            $busy = DB::table('employees')->where('department_id', $department->id)->exists()
                || DB::table('departments')->where('parent_id', $department->id)->exists()
                || DB::table('designations')->where('department_id', $department->id)->exists();

            if ($busy || ! $this->tryDelete('departments', (int) $department->id)) {
                $this->report['department_kept_in_use'][] = (string) $department->name;
            }
        }
    }

    private function tryDelete(string $table, int $id): bool
    {
        try {
            DB::transaction(fn () => DB::table($table)->where('id', $id)->delete());

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function rebuildAttendance(): void
    {
        $start = AttendanceClock::startDate();

        if ($start === null) {
            return;
        }

        try {
            $today = app(AttendanceClock::class)->attendanceToday();
            $from = max($start, self::SALARY_FROM);

            if ($from <= $today) {
                app(AttendanceRebuilder::class)->rebuildRange($from, $today);
            }
        } catch (Throwable $e) {
            Log::warning('Attendance rebuild after the staff sheet failed: '.$e->getMessage());
        }
    }
};
