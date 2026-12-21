<?php

namespace App\Services;

use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class UploadService
{

    public function processSingleImageUpload($validatedData): array
    {
        $image = $validatedData['image'] ?? null;

        if (!$image || !$image->isValid()) {
            throw new Exception('Invalid image provided');
        }

        $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf'];
        $detectedExtension = strtolower((string) $image->extension());

        if (!$detectedExtension || !in_array($detectedExtension, $allowedExtensions, true)) {
            throw new Exception('Unsupported or unsafe file type provided');
        }

        $filename = time() . '_' . Str::random(10) . '.' . $detectedExtension;

        $path = $image->storeAs('images', $filename, 'public');

        if (!$path) {
            throw new Exception('Failed to store image');
        }

        return [
            'path' => $path,
            'url' => Storage::disk('public')->url($path),
        ];
    }

}
