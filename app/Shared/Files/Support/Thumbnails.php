<?php

declare(strict_types=1);

namespace App\Shared\Files\Support;

use App\Shared\Files\Models\FileAttachment;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Small pictures for a list (user, 2026-11-24): the artwork column of Order
 * Summary and the requisition sheet showed each picture only after its own
 * two requests (the permission check, then the signed download), one after
 * another — a page of fifty rows filled in slowly. A list now carries each
 * row's picture inline as a data URI, so the pictures are there with the
 * page; a click still opens the full picture.
 *
 * A tiny picture goes as it is. A bigger one is shrunk to 120 px on its
 * longest side, once, and kept beside the file as a JPEG of a few KB (the
 * server is short of RAM and the phones are on Wi-Fi, so the list stays light;
 * the user is fine with small pictures, 2026-12-04 — a tap still opens the
 * original). GD reads JPEG and WebP since the image fix of 2026-12-04 (before
 * it, a big JPEG had no small copy and the phone showed only an icon); a
 * picture GD still cannot read is left to load on its own.
 */
final class Thumbnails
{
    public const SIZE = 120;

    /** A picture up to this size goes inline as it is. */
    public const AS_IS_BYTES = 4 * 1024;

    /** JPEG quality of a shrunk picture. */
    public const QUALITY = 70;

    /** The most a list carries inline (beyond, the cells load the pictures themselves). */
    public const MAX_ROWS = 300;

    /**
     * @param  list<string|null>  $ids  file ids (blanks and repeats are fine)
     * @return array<string, string> file id => data URI, for the pictures that could be read
     */
    public static function many(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn ($id) => is_string($id) && strlen($id) === 26)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (FileAttachment::query()->whereIn('id', $ids)->get(['id', 'company_id', 'disk', 'path', 'mime_type', 'size_bytes', 'scan_status']) as $file) {
            if (! str_starts_with((string) $file->mime_type, 'image/') || ! $file->isDownloadable()) {
                continue;
            }
            $uri = self::uri($file);
            if ($uri !== null) {
                $out[$file->id] = $uri;
            }
        }

        return $out;
    }

    private static function uri(FileAttachment $file): ?string
    {
        $small = self::small($file);

        return $small === null ? null : 'data:'.$small[0].';base64,'.base64_encode($small[1]);
    }

    /**
     * A picture's small copy as [type, bytes] — a tiny one as it is, a bigger one
     * shrunk — or null when it cannot be read (the phone's /files/{id}/view?size=thumb too).
     *
     * @return array{0: string, 1: string}|null
     */
    public static function small(FileAttachment $file): ?array
    {
        $disk = Storage::disk($file->disk);
        try {
            if ((int) $file->size_bytes > 0 && (int) $file->size_bytes <= self::AS_IS_BYTES) {
                return $disk->exists($file->path) ? [(string) $file->mime_type, (string) $disk->get($file->path)] : null;
            }
            $jpeg = self::shrunk($file);

            return $jpeg === null ? null : ['image/jpeg', $jpeg];
        } catch (Throwable) {
            return null;
        }
    }

    /** A big picture shrunk: made once, then read from where it was kept; null when GD cannot read it. */
    private static function shrunk(FileAttachment $file): ?string
    {
        $disk = Storage::disk($file->disk);
        $kept = 'thumbs/'.($file->company_id ?: 'shared').'/'.$file->id.'-'.self::SIZE.'.jpg';
        if ($disk->exists($kept)) {
            // A kept copy the server cannot read (made by root from the console) is made again rather than lost.
            try {
                $old = $disk->get($kept);
                if (is_string($old) && $old !== '') {
                    return $old;
                }
            } catch (Throwable) {
            }
        }
        if (! function_exists('imagecreatefromstring') || ! $disk->exists($file->path)) {
            return null;
        }
        $src = @imagecreatefromstring((string) $disk->get($file->path));
        if ($src === false) {
            return null;
        }
        [$w, $h] = [imagesx($src), imagesy($src)];
        $scale = min(1, self::SIZE / max($w, $h, 1));
        [$tw, $th] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        $dst = imagecreatetruecolor($tw, $th);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // a transparent picture on white, as the sheet shows it
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $w, $h);
        ob_start();
        imagejpeg($dst, null, self::QUALITY);
        $bytes = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);
        // Kept for next time when it can be; a folder the server cannot write to still lets the picture show (2026-12-04).
        try {
            $disk->put($kept, $bytes);
        } catch (Throwable) {
        }

        return $bytes;
    }
}
