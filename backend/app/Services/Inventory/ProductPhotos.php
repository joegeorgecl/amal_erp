<?php

namespace App\Services\Inventory;

use App\Models\Tenant\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One small picture for each product. */
class ProductPhotos
{
    private const TYPES = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];

    private const MAX_BYTES = 300_000;

    /** What the form sends for a new picture is data:image/…;base64,… and for one that stays its key. */
    public static function isNew(?string $photo): bool
    {
        return $photo !== null && str_starts_with($photo, 'data:');
    }

    /** @return array{mime: string, data: string}|null the picture in base64, or null if it is not one we accept */
    public static function read(string $photo): ?array
    {
        $bytes = base64_decode(Str::after($photo, ';base64,'), true);
        if (! $bytes || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        // The file itself says what it is. What the sender calls it does not count.
        $info = @getimagesizefromstring($bytes);
        $mime = $info ? self::TYPES[$info[2]] ?? null : null;

        return $mime && max($info[0], $info[1]) <= 1000 ? ['mime' => $mime, 'data' => base64_encode($bytes)] : null;
    }

    public function save(Product $product, ?string $photo): void
    {
        if ($photo !== null && ! self::isNew($photo)) {
            return;
        }
        $read = $photo === null ? null : self::read($photo);
        DB::table('product_photos')->where('product_id', $product->id)->delete();
        // A new key for each picture, so browsers may keep a picture for good.
        $key = $read ? Str::lower(Str::random(32)) : null;
        if ($read) {
            DB::insert("INSERT INTO product_photos (product_id, key, mime, data) VALUES (?, ?, ?, decode(?, 'base64'))", [$product->id, $key, $read['mime'], $read['data']]);
        }
        $product->forceFill(['photo' => $key])->save();
    }

    /** @return array{mime: string, bytes: string}|null */
    public function find(string $key): ?array
    {
        $row = DB::selectOne("SELECT mime, encode(data, 'base64') AS data FROM product_photos WHERE key = ?", [$key]);

        return $row ? ['mime' => $row->mime, 'bytes' => base64_decode($row->data)] : null;
    }
}
