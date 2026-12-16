<?php

namespace App\Helpers;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class CommonHelper
{
    /**
     * Upload new image.
     */
    public static function uploadProfileImage(
        $image,
        $path = 'profiles'
    ) {
        $path = trim($path, '/');

        $destinationPath = public_path($path);

        if (!File::isDirectory($destinationPath)) {
            File::makeDirectory(
                $destinationPath,
                0775,
                true
            );
        }

        $imageName = Str::uuid() . '.' . $image->extension();

        $image->move($destinationPath, $imageName);

        return $path . '/' . $imageName;
    }

    /**
     * Delete existing image.
     */
    public static function deleteProfileImage($path)
    {
        if (empty($path)) {
            return false;
        }

        if (filter_var($path, FILTER_VALIDATE_URL)) {
            return false;
        }

        $fullPath = realpath(public_path($path));
        $publicRoot = realpath(public_path());

        if (
            !$fullPath ||
            !$publicRoot ||
            !str_starts_with(
                $fullPath,
                $publicRoot . DIRECTORY_SEPARATOR
            )
        ) {
            return false;
        }

        if (File::isFile($fullPath)) {
            return File::delete($fullPath);
        }

        return false;
    }
}
