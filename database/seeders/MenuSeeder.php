<?php

namespace Database\Seeders;

use App\Modules\Menu\Models\BranchProduct;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\ModifierGroup;
use App\Modules\Menu\Models\Product;
use App\Modules\Platform\Models\Tenant;
use Illuminate\Database\Seeder;

/**
 * Realistic bilingual Dhaka restaurant menu for the demo tenants.
 * Prices are integer paisa. Both tenants get overlapping product names
 * (isolation tests rely on it); branch overrides and one 86'd item are
 * included so pricing/availability paths are exercised by demo data.
 */
class MenuSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Tenant::query()->get() as $tenant) {
            $this->seedTenant($tenant);
        }
    }

    private function seedTenant(Tenant $tenant): void
    {
        $categories = collect([
            ['biryani', 'Biryani & Rice', 'বিরিয়ানি ও ভাত', 1],
            ['kebab', 'Kebabs & Grill', 'কাবাব ও গ্রিল', 2],
            ['curry', 'Curries', 'কারি', 3],
            ['bread', 'Breads', 'রুটি ও নান', 4],
            ['drinks', 'Drinks & Desserts', 'পানীয় ও মিষ্টি', 5],
        ])->mapWithKeys(fn ($row) => [$row[0] => Category::firstOrCreate(
            ['tenant_id' => $tenant->id, 'slug' => $row[0]],
            ['name_en' => $row[1], 'name_bn' => $row[2], 'sort_order' => $row[3], 'is_active' => true],
        )]);

        // [category, name_en, name_bn, price ৳, station, spice]
        $products = [
            ['biryani', 'Chicken Biryani', 'চিকেন বিরিয়ানি', 280, 'kitchen', 2],
            ['biryani', 'Beef Biryani', 'বিফ বিরিয়ানি', 350, 'kitchen', 2],
            ['biryani', 'Mutton Kacchi Biryani', 'মাটন কাচ্চি বিরিয়ানি', 450, 'kitchen', 3],
            ['biryani', 'Vegetable Pulao', 'সবজি পোলাও', 180, 'kitchen', 1],
            ['kebab', 'Chicken Tikka Kebab', 'চিকেন টিক্কা কাবাব', 320, 'grill', 3],
            ['kebab', 'Beef Seekh Kebab', 'বিফ শিক কাবাব', 380, 'grill', 3],
            ['kebab', 'Grilled Chicken (Half)', 'গ্রিলড চিকেন (হাফ)', 420, 'grill', 2],
            ['curry', 'Beef Bhuna', 'বিফ ভুনা', 340, 'kitchen', 3],
            ['curry', 'Chicken Roast', 'চিকেন রোস্ট', 260, 'kitchen', 2],
            ['curry', 'Dal Fry', 'ডাল ফ্রাই', 120, 'kitchen', 1],
            ['bread', 'Butter Naan', 'বাটার নান', 60, 'kitchen', 0],
            ['bread', 'Garlic Naan', 'গার্লিক নান', 80, 'kitchen', 0],
            ['drinks', 'Borhani', 'বোরহানি', 70, 'bar', 0],
            ['drinks', 'Sweet Lassi', 'মিষ্টি লাচ্ছি', 90, 'bar', 0],
            ['drinks', 'Firni', 'ফিরনি', 110, 'bar', 0],
        ];

        // Allergen data checked against the demo recipes. Borhani is
        // deliberately left unverified so the public menu demonstrates
        // the "not confirmed — ask staff" state.
        $allergenMap = [
            'Chicken Biryani' => ['egg'],
            'Beef Biryani' => [],
            'Mutton Kacchi Biryani' => ['egg', 'milk'],
            'Vegetable Pulao' => [],
            'Chicken Tikka Kebab' => ['milk'],
            'Beef Seekh Kebab' => [],
            'Grilled Chicken (Half)' => [],
            'Beef Bhuna' => [],
            'Chicken Roast' => ['egg'],
            'Dal Fry' => [],
            'Butter Naan' => ['gluten', 'milk'],
            'Garlic Naan' => ['gluten', 'milk'],
            'Sweet Lassi' => ['milk'],
            'Firni' => ['milk', 'nuts'],
        ];

        $created = [];
        foreach ($products as $i => [$cat, $en, $bn, $taka, $station, $spice]) {
            $created[$en] = Product::firstOrCreate(
                ['tenant_id' => $tenant->id, 'name_en' => $en],
                [
                    'category_id' => $categories[$cat]->id,
                    'name_bn' => $bn,
                    'description_en' => $en.' — house speciality, served hot.',
                    'description_bn' => $bn.' — ঘরোয়া স্বাদে গরম পরিবেশন।',
                    'price_minor' => $taka * 100,
                    'prep_minutes' => 12,
                    'station' => $station,
                    'spice_level' => $spice,
                    'dietary_tags' => [
                        'Vegetable Pulao' => ['vegetarian', 'vegan', 'halal'],
                        'Dal Fry' => ['vegetarian', 'halal'],
                        'Butter Naan' => ['vegetarian', 'halal'],
                        'Garlic Naan' => ['vegetarian', 'halal'],
                        'Firni' => ['vegetarian', 'halal'],
                        'Sweet Lassi' => ['vegetarian', 'halal'],
                        'Borhani' => ['vegetarian', 'halal'],
                    ][$en] ?? ['halal'],
                    'allergens' => $allergenMap[$en] ?? null,
                    'allergens_verified' => array_key_exists($en, $allergenMap),
                    'is_available' => true,
                    'sort_order' => $i,
                ],
            );
        }

        // Modifier groups: spice level on curries/biryani category, extras on kacchi.
        $spice = ModifierGroup::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name_en' => 'Spice level'],
            ['category_id' => $categories['biryani']->id, 'name_bn' => 'ঝালের মাত্রা', 'min_select' => 0, 'max_select' => 1, 'is_required' => false],
        );
        foreach ([['Mild', 'কম ঝাল', 0], ['Medium', 'মাঝারি ঝাল', 0], ['Hot', 'বেশি ঝাল', 0]] as [$en, $bn, $delta]) {
            Modifier::firstOrCreate(
                ['tenant_id' => $tenant->id, 'modifier_group_id' => $spice->id, 'name_en' => $en],
                ['name_bn' => $bn, 'price_delta_minor' => $delta, 'is_available' => true],
            );
        }

        $extras = ModifierGroup::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name_en' => 'Extras'],
            ['product_id' => $created['Mutton Kacchi Biryani']->id, 'name_bn' => 'অতিরিক্ত', 'min_select' => 0, 'max_select' => 3, 'is_required' => false],
        );
        foreach ([['Extra egg', 'অতিরিক্ত ডিম', 3000], ['Extra potato', 'অতিরিক্ত আলু', 2000], ['Extra meat piece', 'অতিরিক্ত মাংস', 12000]] as [$en, $bn, $delta]) {
            Modifier::firstOrCreate(
                ['tenant_id' => $tenant->id, 'modifier_group_id' => $extras->id, 'name_en' => $en],
                ['name_bn' => $bn, 'price_delta_minor' => $delta, 'is_available' => true],
            );
        }

        // Branch variation: second branch charges more for kacchi and 86s firni.
        $branches = $tenant->branches()->orderBy('id')->get();
        if ($branches->count() > 1) {
            $second = $branches[1];
            BranchProduct::firstOrCreate(
                ['branch_id' => $second->id, 'product_id' => $created['Mutton Kacchi Biryani']->id],
                ['tenant_id' => $tenant->id, 'price_override_minor' => 48000, 'is_available' => true],
            );
            BranchProduct::firstOrCreate(
                ['branch_id' => $second->id, 'product_id' => $created['Firni']->id],
                ['tenant_id' => $tenant->id, 'price_override_minor' => null, 'is_available' => false],
            );
        }
    }
}
