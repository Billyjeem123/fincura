<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\GiftCardCategory;
use App\Models\GiftCardList;
use Illuminate\Database\Seeder;

class GiftCardSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $categories = [
            [
                'name' => 'Apple',
                'sub_categories' => [
                    ['name' => 'USA Apple Store/iTunes (10-499) Physical', 'rate' => 850],
                    ['name' => 'UK Apple Store/iTunes (10-499) Physical', 'rate' => 800],
                    ['name' => 'USA Apple Store/iTunes E-code', 'rate' => 750],
                ]
            ],
            [
                'name' => 'Amazon',
                'sub_categories' => [
                    ['name' => 'Australia Amazon Ecode (25 and above)', 'rate' => 600],
                    ['name' => 'Australia Amazon No Receipt (25 and above)', 'rate' => 550],
                    ['name' => 'Australia Amazon With Receipt (25 and above)', 'rate' => 650],
                    ['name' => 'Canada Amazon Ecode (25 and above)', 'rate' => 620],
                    ['name' => 'Germany Amazon Ecode (25 and above)', 'rate' => 610],
                ]
            ],
            [
                'name' => 'Steam',
                'sub_categories' => [
                    ['name' => 'USA Steam Physical/Ecode {5-200}', 'rate' => 900],
                    ['name' => 'UK Steam Physical/Ecode {5-200}', 'rate' => 880],
                    ['name' => 'EUR Steam Physical/Ecode {5-200}', 'rate' => 870],
                ]
            ],
            [
                'name' => 'Visa',
                'sub_categories' => [
                    ['name' => 'USA Visa Physical (25-500)', 'rate' => 820],
                    ['name' => 'UK Visa Physical (25-500)', 'rate' => 810],
                ]
            ],
            [
                'name' => 'Google Play',
                'sub_categories' => [
                    ['name' => 'USA Google Play Physical {5-200}', 'rate' => 840],
                    ['name' => 'UK Google Play Physical {5-200}', 'rate' => 830],
                    ['name' => 'USA Google Play E-code', 'rate' => 780],
                ]
            ],
        ];

        foreach ($categories as $catData) {
            $category = GiftCardCategory::create([
                'name' => $catData['name'],
                'status' => 'active',
            ]);

            foreach ($catData['sub_categories'] as $subCat) {
                GiftCardList::create([
                    'category_id' => $category->id,
                    'name' => $subCat['name'],
                    'rate' => $subCat['rate'],
                    'status' => 'active',
                ]);
            }
        }
    }
}
