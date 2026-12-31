<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

final class MediaUploadRules
{
    public const INCIDENT_SHA256 = '7c3d0fb4cb33a7d23d302c256d286761e9271e7a2fdba65ecd8b9b8bc5b23108';

    public static function image(): array
    {
        return ['sometimes', 'nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'extensions:jpg,jpeg,png,webp,gif', 'max:10240'];
    }

    public static function banner(): array
    {
        return ['sometimes', 'nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif,mp4,webm,ogg,mov,m4v', 'extensions:jpg,jpeg,png,webp,gif,mp4,webm,ogg,mov,m4v', 'max:256000'];
    }

    public static function rejectIncidentFile(?UploadedFile $file, string $field): void
    {
        if ($file !== null && $file->isValid() && hash_file('sha256', $file->getRealPath()) === self::INCIDENT_SHA256) {
            throw ValidationException::withMessages([$field => 'Este archivo fue retirado por un incidente y no puede volver a publicarse.']);
        }
    }
}
