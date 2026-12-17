<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Modules\Clients\Infrastructure\Client;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Client>
 */
final class ClientFactory extends Factory
{
    protected $model = Client::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
            'sector' => 'restaurant',
            'city' => 'Erbil',
            'languages' => ['ckb', 'en'],
            'status' => 'active',
            'timezone' => 'Asia/Baghdad',
        ];
    }
}
