<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\BannerResource;
use App\Models\Banner;
use Illuminate\Http\JsonResponse;

/** GET /api/v1/banners: the slides the home page shows right now (public). */
class BannerController extends Controller
{
    public function index(): JsonResponse
    {
        $banners = Banner::query()
            ->live()
            ->ordered()
            ->limit(Banner::MAX_VISIBLE)
            ->get();

        return response()->json([
            'success' => true,
            'data'    => BannerResource::collection($banners),
        ]);
    }
}
