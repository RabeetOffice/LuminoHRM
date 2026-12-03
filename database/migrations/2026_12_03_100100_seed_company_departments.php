<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Data migration: production runs `migrate --force` but never seeds. Adds this company's departments, sub-departments
// and designations where they are missing, matched by name (case-insensitive, as the app compares names). It never
// renames, moves or deletes anything, with one exception: a sub-department name below that already exists at top level,
// with no parent and no sub-departments of its own, is placed under Production. Running it again changes nothing.
// Query builder only: no model events, no audit entry (a system write). Frozen values: later changes to the models
// never change what this writes.
//
// Test databases start empty (the tests build their own organisation), so up() does nothing under the test runner;
// the tests call apply() directly.
return new class extends Migration
{
    /** @var array<string, list<string>> */
    private const TOP_LEVEL = [
        'HR' => ['HR'],
        'IT' => ['IT'],
        'Production' => ['Production Staff'],
        'UK Sales' => ['Unit Head UK Sales', 'Lead Project Manager - Upseller', 'Upseller', 'Front Seller', 'Project Manager', 'Sales Executive'],
        'UK & Ireland Sales' => ['Upseller', 'Project Manager'],
        'Australia Sales' => ['Upseller', 'Project Manager', 'Sr. President Sales', 'VP Sales', 'Front Seller', 'Sales Executive'],
    ];

    private const PARENT = 'Production';

    /** @var array<string, list<string>> */
    private const PRODUCTION_CHILDREN = [
        'Development' => ['Developer', 'Sr. Developer'],
        'Design' => ['Designer', 'Creative Strategist'],
        'SEO' => ['SEO Specialist'],
        'Content Writing' => ['Content Writer'],
        'Social Media' => ['Social Media Marketer', 'Social Media Intern'],
        'Video Editing' => ['Video Editor', 'Video Editor Intern'],
    ];

    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $this->apply();
    }

    public function apply(): void
    {
        DB::transaction(function (): void {
            foreach (self::TOP_LEVEL as $name => $designations) {
                $this->designations($this->department($name, null), $designations);
            }

            $parent = DB::table('departments')->whereRaw('LOWER(name) = ?', [mb_strtolower(self::PARENT)])->first(['id', 'parent_id']);
            // Production is placed at top level above; should it already sit under another department, its would-be
            // children stay where they are (one level only).
            $parentId = $parent !== null && $parent->parent_id === null ? (int) $parent->id : null;

            foreach (self::PRODUCTION_CHILDREN as $name => $designations) {
                $this->designations($this->department($name, $parentId), $designations);
            }
        });
    }

    public function down(): void
    {
        // Intentionally empty: the company's data stays.
    }

    /** The id of the department with this name, created (under $parentId) when missing. */
    private function department(string $name, ?int $parentId): int
    {
        $existing = DB::table('departments')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->lockForUpdate()->first(['id', 'parent_id']);

        if ($existing === null) {
            $now = now();

            return (int) DB::table('departments')->insertGetId([
                'name' => $name,
                'parent_id' => $parentId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $id = (int) $existing->id;

        // An existing top-level department with no sub-departments of its own moves under the parent; anything
        // else (already under some department, or a parent itself) is left alone.
        if ($parentId !== null && $existing->parent_id === null && $id !== $parentId
            && ! DB::table('departments')->where('parent_id', $id)->exists()) {
            DB::table('departments')->where('id', $id)->update(['parent_id' => $parentId, 'updated_at' => now()]);
        }

        return $id;
    }

    /** @param  list<string>  $names */
    private function designations(int $departmentId, array $names): void
    {
        foreach ($names as $name) {
            $exists = DB::table('designations')
                ->where('department_id', $departmentId)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->exists();

            if (! $exists) {
                $now = now();
                DB::table('designations')->insert([
                    'department_id' => $departmentId,
                    'name' => $name,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
};
