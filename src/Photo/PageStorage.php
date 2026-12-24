<?php

declare(strict_types=1);

namespace App\Photo;

use App\Ai\GenerationFailed;
use App\Entity\PhotoJob;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class PageStorage
{
    public const MAX_BYTES = 1048576;
    public const MAX_SIDE = 2048;

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/photos/%kernel.environment%')]
        private string $root,
    ) {
    }

    /** @return array<int,string> */
    public function sanitize(mixed $files): array
    {
        if (!is_array($files) || !array_is_list($files) || !$files || count($files) > PhotoJob::MAX_PAGES) {
            throw new GenerationFailed('invalid_photo', 400);
        }
        $images = [];
        foreach ($files as $index => $file) {
            if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > self::MAX_BYTES) {
                throw new GenerationFailed('invalid_photo', 400);
            }
            $size = @getimagesize($file->getPathname());
            if (!$size || $size[2] !== IMAGETYPE_JPEG || min($size[0], $size[1]) < 64 || max($size[0], $size[1]) > self::MAX_SIDE) {
                throw new GenerationFailed('invalid_photo', 400);
            }
            $image = @imagecreatefromjpeg($file->getPathname());
            if (!$image) {
                throw new GenerationFailed('invalid_photo', 400);
            }
            // Strip metadata and trailing data even for direct API uploads.
            ob_start();
            try {
                $ok = imagejpeg($image, null, 92);
                $jpeg = ob_get_contents();
            } finally {
                ob_end_clean();
                unset($image);
            }
            if (!$ok || !$jpeg || strlen($jpeg) > 2 * self::MAX_BYTES) {
                throw new GenerationFailed('invalid_photo', 400);
            }
            $images[$index + 1] = $jpeg;
        }

        return $images;
    }

    public function write(string $id, #[\SensitiveParameter] array $images): void
    {
        $dir = $this->directory($id);
        if (!@mkdir($dir, 0700, true)) {
            throw new GenerationFailed('photo_storage_unavailable', 503);
        }
        try {
            foreach ($images as $page => $jpeg) {
                if (@file_put_contents("$dir/$page.jpg", $jpeg) !== strlen($jpeg)) {
                    throw new GenerationFailed('photo_storage_unavailable', 503);
                }
            }
        } catch (\Throwable $e) {
            $this->remove($id);
            throw $e;
        }
    }

    public function read(string $id, array $pages): array
    {
        $dir = $this->directory($id);
        $images = [];
        foreach ($pages as $page) {
            $jpeg = @file_get_contents("$dir/$page.jpg");
            if (!$jpeg) {
                throw new GenerationFailed('photo_missing', 410);
            }
            $images[$page] = $jpeg;
        }

        return $images;
    }

    public function remove(string $id, ?array $pages = null): void
    {
        $dir = $this->directory($id);
        foreach ($pages ?? range(1, PhotoJob::MAX_PAGES) as $page) {
            @unlink("$dir/$page.jpg");
        }
        @rmdir($dir);
    }

    public function prune(int $now): void
    {
        foreach (glob($this->root.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (is_link($dir) || !preg_match('/^[a-f0-9]{64}$/D', basename($dir))) {
                continue;
            }
            $removed = false;
            foreach (glob($dir.'/*.jpg') ?: [] as $file) {
                if (@filemtime($file) <= $now - PhotoJob::TTL) {
                    $removed = @unlink($file) || $removed;
                }
            }
            if ($removed || @filemtime($dir) <= $now - PhotoJob::TTL) {
                @rmdir($dir);
            }
        }
    }

    private function directory(string $id): string
    {
        return $this->root.'/'.hash('sha256', $id);
    }
}
