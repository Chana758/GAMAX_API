<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

// GET /sitemap.xml: every shop page search engines should know (built from the database,
// cached for an hour). The links point to the storefront (FRONTEND_URL).
class SitemapController extends Controller
{
    public function __invoke(): Response
    {
        $xml = Cache::remember('sitemap.xml', now()->addHour(), function () {
            $front = rtrim((string) config('app.frontend_url'), '/');
            $urls = [];

            foreach (['' => '1.0', '/deals' => '0.8', '/category/all' => '0.8', '/build-pc' => '0.6', '/about' => '0.4', '/faqs' => '0.5', '/contact' => '0.4'] as $path => $priority) {
                $urls[] = ['loc' => $front.($path ?: '/'), 'priority' => $priority];
            }

            Category::query()->whereHas('products', fn ($q) => $q->where('is_active', true))->get(['slug', 'updated_at'])
                ->each(function ($c) use (&$urls, $front) {
                    $urls[] = ['loc' => "{$front}/category/{$c->slug}", 'lastmod' => $c->updated_at, 'priority' => '0.7'];
                });

            Product::query()->where('is_active', true)->orderByDesc('id')->get(['slug', 'updated_at'])
                ->each(function ($p) use (&$urls, $front) {
                    $urls[] = ['loc' => "{$front}/product/{$p->slug}", 'lastmod' => $p->updated_at, 'priority' => '0.9'];
                });

            $out = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
            foreach ($urls as $u) {
                $out .= '  <url><loc>'.e($u['loc']).'</loc>'
                    .(isset($u['lastmod']) && $u['lastmod'] ? '<lastmod>'.$u['lastmod']->toDateString().'</lastmod>' : '')
                    .'<priority>'.$u['priority'].'</priority></url>'."\n";
            }

            return $out.'</urlset>'."\n";
        });

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}
