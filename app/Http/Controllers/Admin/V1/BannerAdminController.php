<?php

namespace App\Http\Controllers\Admin\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\BannerRequest;
use App\Http\Resources\BannerResource;
use App\Models\Banner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** /api/v1/admin/banners: home page slides (permissions banner.*). */
class BannerAdminController extends Controller
{
    private const IMAGE_FIELDS = ['image', 'mobile_image'];

    /** Every banner, in the order the home page uses. */
    public function index(): JsonResponse
    {
        $this->authorize('viewAny', Banner::class);

        return response()->json([
            'success' => true,
            'data'    => BannerResource::collection(Banner::query()->ordered()->get()),
        ]);
    }

    public function store(BannerRequest $request): JsonResponse
    {
        $this->authorize('create', Banner::class);

        $data = $request->bannerData();
        // New banners go to the end of the list unless an order is given
        $data['sort_order'] ??= (int) Banner::max('sort_order') + 1;

        $banner = Banner::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Banner created.',
            'data'    => new BannerResource($banner->fresh()),
        ], Response::HTTP_CREATED);
    }

    public function show(Banner $banner): JsonResponse
    {
        $this->authorize('view', $banner);

        return response()->json([
            'success' => true,
            'data'    => new BannerResource($banner),
        ]);
    }

    public function update(BannerRequest $request, Banner $banner): JsonResponse
    {
        $this->authorize('update', $banner);

        $old = $banner->only(self::IMAGE_FIELDS);
        $banner->update($request->bannerData());

        // A replaced picture is no longer needed
        foreach (self::IMAGE_FIELDS as $field) {
            if ($old[$field] !== $banner->{$field}) {
                $this->deleteImage($old[$field]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Banner updated.',
            'data'    => new BannerResource($banner->fresh()),
        ]);
    }

    public function destroy(Banner $banner): JsonResponse
    {
        $this->authorize('delete', $banner);

        $images = $banner->only(self::IMAGE_FIELDS);
        $banner->delete();
        array_map(fn ($path) => $this->deleteImage($path), $images);

        return response()->json([
            'success' => true,
            'message' => 'Banner deleted.',
        ]);
    }

    /** POST /admin/banners/reorder { ids: [3, 1, 2] }: the first id is shown first. */
    public function reorder(Request $request): JsonResponse
    {
        $this->authorize('update', new Banner());

        $ids = $request->validate([
            'ids'   => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct', 'exists:banners,id'],
        ])['ids'];

        DB::transaction(function () use ($ids) {
            foreach ($ids as $position => $id) {
                Banner::whereKey($id)->update(['sort_order' => $position + 1]);
            }
        });

        return $this->index();
    }

    /** Uploaded files only (demo pictures in the storefront are not ours to delete). */
    private function deleteImage(?string $path): void
    {
        if (! $path || ! Str::startsWith($path, '/storage/banners/')) {
            return;
        }

        $stillUsed = Banner::where('image', $path)->orWhere('mobile_image', $path)->exists();
        if (! $stillUsed) {
            Storage::disk('public')->delete(Str::after($path, '/storage/'));
        }
    }
}
