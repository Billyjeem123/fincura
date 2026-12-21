<?php

namespace App\Services;

use App\Helpers\KycLogger;
use App\Helpers\Utility;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver;
use Illuminate\Support\Facades\Storage;

class ImageUrlConverter
{
    /**
     * Download image from URL, compress to under maxSizeKb,
     * save locally for debugging, return binary content
     */
    public function compressAndGetContent(string $url, string $fieldName, int $maxSizeKb = 140): array
    {
        try {
            Utility::assertSafeExternalUrl($url);

            #  Download raw bytes first — Intervention can't always read URLs directly
            $response = Http::withoutRedirecting()->withHeaders([
                'User-Agent' => 'Mozilla/5.0',
                'Accept' => 'image/*,*/*',
            ])->timeout(30)->get($url);

            if (!$response->successful()) {
                throw new \Exception("Failed to download image. Status: " . $response->status());
            }

            $rawBytes = $response->body();

            if (empty($rawBytes)) {
                throw new \Exception("Downloaded image is empty for URL: {$url}");
            }

            $manager = new ImageManager(new Driver());
            $image = $manager->read($rawBytes); #  ✅ Pass raw bytes, not URL

            $maxBytes = $maxSizeKb * 1024;
            $quality = 85;
            $encoded = null;

            #  Step 1: Quality reduction
            while ($quality >= 10) {
                $encoded = $image->toJpeg($quality);
                if (strlen((string)$encoded) <= $maxBytes) {
                    break;
                }
                $quality -= 10;
            }

            #  Step 2: Resize if still too large
            if ($encoded === null || strlen((string)$encoded) > $maxBytes) {
                $scale = 0.8;
                while ($scale > 0.1) {
                    $newWidth = (int)($image->width() * $scale);
                    $newHeight = (int)($image->height() * $scale);
                    $encoded = $image->resize($newWidth, $newHeight)->toJpeg(70);

                    if (strlen((string)$encoded) <= $maxBytes) {
                        break;
                    }
                    $scale -= 0.1;
                }
            }

            $binaryContent = (string)$encoded;
            $finalSizeKb = round(strlen($binaryContent) / 1024, 2);
            $filename = "{$fieldName}.jpg";

            #  Save locally for testing
            $savePath = storage_path("app/public/9psb_uploads/{$filename}");
            if (!is_dir(dirname($savePath))) {
                mkdir(dirname($savePath), 0755, true);
            }
            file_put_contents($savePath, $binaryContent);

            KycLogger::log("Image compressed and saved", [
                'field' => $fieldName,
                'source_url' => $url,
                'final_size_kb' => $finalSizeKb,
                'quality_used' => $quality,
            ]);

            return [
                'content' => $binaryContent,
                'filename' => $filename,
                'size_kb' => $finalSizeKb,
            ];

        } catch (\Throwable $e) {
            KycLogger::log("Image compression failed", [
                'field' => $fieldName,
                'url' => $url,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }


    /**
     * Downloads an image from a URL, converts it to JPG,
     * and saves it directly to your server.
     */
    public function saveImageFromUrl(?string $url): ?string
    {
        if (empty($url) || strlen($url) < 10) {
            return null;
        }

        try {
            Utility::assertSafeExternalUrl($url);

            $response = Http::withoutRedirecting()->withHeaders([
                'User-Agent' => 'Mozilla/5.0',
                'Accept' => 'image/*'
            ])->timeout(15)->get($url);

            if (!$response->successful()) {
                KycLogger::log("URL returned bad HTTP status: " . $response->status(), ['url' => $url]);
                return null; // Return null gracefully if site is down or 404s
            }

            $imageData = $response->body();

            if (empty($imageData) || strlen($imageData) === 0) {
                KycLogger::log("URL is valid but returned an empty body (0 bytes)", ['url' => $url]);
                return null;
            }

            $manager = new ImageManager(new Driver());

            try {
                $image = $manager->read($imageData);
            } catch (\Exception $decodeError) {
                KycLogger::error("Failed to decode image data. Content might be corrupted text/HTML instead of an image.", [
                    'url' => $url,
                    'error' => $decodeError->getMessage()
                ]);
                return null;
            }

            //  Save the processed image
            $encoded = $image->toJpeg(90);
            $filename = Str::random(6) . '_' . time();
            $path = "kyc_images/{$filename}.jpg";

            Storage::disk('public')->put($path, (string)$encoded);

            return Storage::url($path);

        } catch (\Throwable $e) {
            // This catches network dropouts, DNS failures, and any unexpected anomalies
            KycLogger::error("Fallback catch triggered for image download: " . $e->getMessage(), ['url' => $url]);
            return null;
        }
    }

}

