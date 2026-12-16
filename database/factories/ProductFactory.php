<?php

namespace Database\Factories;

use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Platform\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Product> */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'category_id' => Category::factory(),
            'name_en' => fake()->words(3, true),
            'name_bn' => 'খাবার '.fake()->word(),
            'price_minor' => fake()->numberBetween(5000, 90000),
            'prep_minutes' => 10,
            'station' => 'kitchen',
            'is_available' => true,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Product $product) {
            if ($product->category_id && $product->relationLoaded('category') === false) {
                $product->tenant_id = Category::find($product->category_id)?->tenant_id ?? $product->tenant_id;
            }
        });
    }
}
