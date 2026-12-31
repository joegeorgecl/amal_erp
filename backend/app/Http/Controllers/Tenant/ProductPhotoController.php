<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Services\Inventory\ProductPhotos;
use Illuminate\Http\Response;

/** Pictures load without a sign-in, because an <img> cannot send one. The long random key is what protects them. */
class ProductPhotoController extends Controller
{
    public function show(string $shop, string $key, ProductPhotos $photos): Response
    {
        $photo = $photos->find($key) ?? abort(404);

        return response($photo['bytes'], 200, [
            'Content-Type' => $photo['mime'], 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=31536000, immutable', // also shows the picture when there is no internet
        ]);
    }
}
