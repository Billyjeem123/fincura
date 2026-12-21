<?php

namespace Tests\Feature;

use App\Models\GiftCardCategory;
use App\Models\GiftCardList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GiftCardApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_list_gift_card_categories(): void
    {
        $user = User::factory()->create();
        GiftCardCategory::create(['name' => 'Apple', 'status' => 'active']);
        GiftCardCategory::create(['name' => 'Amazon', 'status' => 'active']);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/giftcards');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => [
                    '*' => ['id', 'name', 'logo_url', 'status']
                ]
            ])
            ->assertJsonCount(2, 'data');
    }

    public function test_can_get_sub_categories_for_category(): void
    {
        $user = User::factory()->create();
        $category = GiftCardCategory::create(['name' => 'Apple', 'status' => 'active']);
        
        GiftCardList::create([
            'category_id' => $category->id,
            'name' => 'USA Apple Physical',
            'rate' => 800,
            'status' => 'active'
        ]);

        $response = $this->actingAs($user, 'sanctum')->getJson("/api/giftcards/{$category->id}/subcategories");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => [
                    '*' => ['id', 'category_id', 'name', 'rate', 'status']
                ]
            ])
            ->assertJsonCount(1, 'data');
    }
}
