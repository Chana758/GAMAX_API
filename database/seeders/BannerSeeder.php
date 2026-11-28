<?php

namespace Database\Seeders;

use App\Models\Banner;
use Illuminate\Database\Seeder;

/**
 * Four demo slides for the home page. The pictures live in the storefront
 * (EC-GAMAX-Front/public/images/banners). Runs only when there are no banners yet,
 * so it never changes slides the shop made itself.
 *
 * php artisan db:seed --class=BannerSeeder
 */
class BannerSeeder extends Seeder
{
    public function run(): void
    {
        if (Banner::exists()) {
            return;
        }

        $slides = [
            [
                'badge'       => 'New arrival',
                'title'       => 'Next-gen *graphics*',
                'subtitle'    => 'GeForce RTX and Radeon cards with official warranty.',
                'button_text' => 'Shop graphics cards',
                'link'        => '/category/graphic-cards',
                'name'        => 'graphics-cards',
            ],
            [
                'badge'       => 'Laptops',
                'title'       => 'Work hard, *play* harder',
                'subtitle'    => 'Thin gaming laptops and MacBooks, ready to use.',
                'button_text' => 'See laptops',
                'link'        => '/search?q=laptop',
                'name'        => 'gaming-laptops',
            ],
            [
                'badge'       => '180Hz and up',
                'title'       => 'Every frame, *sharper*',
                'subtitle'    => 'Fast IPS and ultrawide monitors for games and work.',
                'button_text' => 'Shop monitors',
                'link'        => '/search?q=monitor',
                'name'        => 'gaming-monitors',
            ],
            [
                'badge'       => 'Build PC',
                'title'       => 'Build your *dream* PC',
                'subtitle'    => 'Pick one part for each slot and add the whole build to your cart.',
                'button_text' => 'Start building',
                'link'        => '/build-pc',
                'name'        => 'build-your-pc',
            ],
        ];

        foreach ($slides as $i => $slide) {
            $name = $slide['name'];
            unset($slide['name']);

            Banner::create($slide + [
                'image'        => "/images/banners/{$name}.jpg",
                'mobile_image' => "/images/banners/{$name}-mobile.jpg",
                'sort_order'   => $i + 1,
                'is_active'    => true,
            ]);
        }
    }
}
