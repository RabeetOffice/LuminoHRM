<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Data migration: adds the common asset categories (desktop, mouse, keyboard, headset ...) next to the five original
// defaults, so each kind of asset gets its own icon. A category is added only when no existing category already names
// the same thing (compared case-insensitively against a few common spellings: "Mobiles" stands for "Phone",
// "Headphones" for "Headset"), so nothing is duplicated and nothing HR named is renamed or removed. New categories go
// after the existing ones, and a category named exactly "Other" moves to the end. Running it again changes nothing.
// Query builder only: no model events, no audit entry (a system write). Frozen values.
// Test databases start with the five defaults and the tests call apply() directly, so up() does nothing under the
// test runner.
return new class extends Migration
{
    /** name => other names that already stand for it (lower case; the name itself is always included). */
    private const COMMON = [
        'Laptop' => ['laptops', 'notebook', 'notebooks'],
        'Desktop' => ['desktops', 'pc', 'pcs', 'computer', 'computers', 'desktop pc'],
        'Monitor' => ['monitors', 'display', 'displays', 'screen', 'screens'],
        'Mouse' => ['mice', 'mouses'],
        'Keyboard' => ['keyboards'],
        'Headset' => ['headsets', 'headphones', 'headphone', 'earphones'],
        'Phone' => ['phones', 'mobile', 'mobiles', 'mobile phone', 'mobile phones', 'smartphone', 'smartphones'],
        'Tablet' => ['tablets', 'ipad', 'ipads'],
        'Charger & Cable' => ['charger', 'chargers', 'cable', 'cables', 'chargers & cables', 'charger and cable', 'chargers and cables'],
        'Webcam' => ['webcams', 'camera', 'cameras'],
        'Printer' => ['printers', 'scanner', 'scanners'],
        'Network Device' => ['network devices', 'network', 'networking', 'router', 'routers'],
        'Chair' => ['chairs'],
        'Desk' => ['desks'],
        'SIM Card' => ['sim', 'sims', 'sim cards'],
        'Storage Drive' => ['storage drives', 'storage', 'usb', 'usb drive', 'usb drives', 'hard drive', 'hard drives', 'usb / hard drive'],
        'Bag' => ['bags', 'laptop bag', 'laptop bags', 'backpack', 'backpacks'],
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
        if (! Schema::hasTable('asset_categories')) {
            return;
        }

        DB::transaction(function (): void {
            $existing = DB::table('asset_categories')->lockForUpdate()->get(['id', 'name', 'sort_order']);
            $taken = array_flip($existing->map(fn ($row): string => mb_strtolower(trim((string) $row->name)))->all());
            $order = (int) $existing->max('sort_order');
            $now = now();
            $rows = [];

            foreach (self::COMMON as $name => $aliases) {
                $names = [mb_strtolower($name), ...$aliases];

                if (collect($names)->contains(fn (string $n): bool => isset($taken[$n]))) {
                    continue;
                }

                $rows[] = ['name' => $name, 'sort_order' => ++$order, 'created_at' => $now, 'updated_at' => $now];
            }

            if ($rows === []) {
                return;
            }

            DB::table('asset_categories')->insert($rows);

            // "Other" stays the last choice.
            DB::table('asset_categories')->whereRaw('LOWER(name) = ?', ['other'])
                ->update(['sort_order' => $order + 1, 'updated_at' => $now]);
        });
    }

    public function down(): void
    {
        // Intentionally empty: categories may be in use by then; HR removes the ones they do not want.
    }
};
