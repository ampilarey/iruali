<?php

use App\Models\Category;
use Illuminate\Database\Migrations\Migration;

/**
 * Starter sub-categories under the departments (Admin → Categories can rename, switch off or delete any of
 * them). Only departments that exist get theirs, and a sub-category whose address exists already is skipped,
 * so this can run on any install without touching what an admin set up.
 */
return new class extends Migration
{
    /** @var array<string, list<array{0: string, 1: string, 2: string}>> department slug => [slug, English, Dhivehi] */
    private const STARTERS = [
        'food-groceries' => [
            ['oils-vinegar', 'Oils & vinegar', 'ތެލާއި ވިނިގަރ'],
            ['spices-condiments', 'Spices & condiments', 'ހަވާދާއި ސޯސް'],
            ['snacks-sweets', 'Snacks & sweets', 'ލުއިކާނާއާއި ފޮނި ތަކެތި'],
            ['drinks', 'Drinks', 'ބުއިންތައް'],
            ['rice-flour-grains', 'Rice, flour & grains', 'ހަނޑޫ، ފުށާއި ގޮވާން'],
            ['fresh-frozen', 'Fresh & frozen', 'ތާޒާ އަދި ގަނޑުކުރި'],
        ],
        'handmade-crafts' => [
            ['lacquer-work', 'Lacquer work', 'ލާއްޖެހުން'],
            ['woven-mats-coir', 'Woven mats & coir', 'ތުންޑުކުނާއާއި ރޯނު'],
            ['jewellery-gifts', 'Jewellery & gifts', 'ގަހަނާއާއި ހަދިޔާ'],
        ],
        'fashion' => [
            ['women', 'Women', 'އަންހެނުން'],
            ['men', 'Men', 'ފިރިހެނުން'],
            ['shoes-bags', 'Shoes & bags', 'ބޫޓާއި ދަބަސް'],
            ['accessories', 'Accessories', 'އެކްސެސަރީޒް'],
        ],
        'home-living' => [
            ['kitchen', 'Kitchen', 'ބަދިގެ'],
            ['furniture', 'Furniture', 'ފަރުނީޗަރު'],
            ['bedding-bath', 'Bedding & bath', 'ތަންމައްޗާއި ފާޚާނާ'],
            ['cleaning', 'Cleaning', 'ސާފުކުރުން'],
        ],
        'electronics' => [
            ['phones-tablets', 'Phones & tablets', 'ފޯނާއި ޓެބްލެޓް'],
            ['phone-accessories', 'Phone accessories', 'ފޯނުގެ އެކްސެސަރީޒް'],
            ['audio', 'Audio', 'އޯޑިއޯ'],
            ['cameras', 'Cameras', 'ކެމެރާ'],
            ['fans-appliances', 'Fans & appliances', 'ފަންކާއާއި އެޕްލަޔަންސް'],
            ['solar-power', 'Solar & power', 'ސޯލާއާއި ކަރަންޓު'],
        ],
        'beauty-wellness' => [
            ['skincare', 'Skincare', 'ހަމުގެ ފަރުވާ'],
            ['hair-care', 'Hair care', 'އިސްތަށިގަނޑުގެ ފަރުވާ'],
            ['perfume', 'Perfume', 'ސެންޓު'],
            ['health-supplements', 'Health & supplements', 'ސިއްހަތާއި ސަޕްލިމެންޓް'],
        ],
        'fishing-marine' => [
            ['fishing-gear', 'Fishing gear', 'މަސްވެރިކަމުގެ ސާމާނު'],
            ['snorkel-dive', 'Snorkel & dive', 'ސްނޯކަލްއާއި ޑައިވް'],
            ['boat-supplies', 'Boat supplies', 'ދޯނީގެ ސާމާނު'],
        ],
        'kids-baby' => [
            ['toys', 'Toys', 'ކުޅޭ ތަކެތި'],
            ['baby-care', 'Baby care', 'ތުއްތު ކުދިންގެ ފަރުވާ'],
            ['school-supplies', 'School supplies', 'ސްކޫލް ތަކެތި'],
        ],
    ];

    public function up(): void
    {
        foreach (self::STARTERS as $departmentSlug => $subs) {
            $department = Category::whereNull('parent_id')->where('slug', $departmentSlug)->first();
            if (! $department) {
                continue;
            }
            foreach ($subs as [$slug, $en, $dv]) {
                if (Category::where('slug', $slug)->exists()) {
                    continue;
                }
                Category::create(['slug' => $slug, 'parent_id' => $department->id, 'name' => ['en' => $en, 'dv' => $dv], 'status' => 'active']);
            }
        }
    }

    public function down(): void
    {
        // Left in place: an admin may have renamed them or listed products under them
    }
};
