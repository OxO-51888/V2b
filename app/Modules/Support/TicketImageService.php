<?php

namespace App\Modules\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpKernel\Exception\HttpException;

class TicketImageService
{
    public function prepare(array $files): array
    {
        abort_if(count($files) > 2, 422, '每条消息最多两张图片');
        $images = [];
        foreach ($files as $file) {
            abort_unless($file instanceof UploadedFile && $file->isValid() && $file->getSize() <= 5242880, 422, '图片不能超过 5 MB');
            $raw = file_get_contents($file->getRealPath());
            $image = null;
            set_error_handler(static function () { throw new \UnexpectedValueException('Invalid image'); });
            try {
                $size = getimagesizefromstring($raw);
                abort_unless($size && in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
                    && $size[0] > 0 && $size[1] > 0 && $size[0] <= 6000 && $size[1] <= 6000
                    && $size[0] * $size[1] <= 6000000, 422, '请选择 JPG、PNG 或 WebP 图片，图片尺寸过大时请压缩后上传');
                $image = imagecreatefromstring($raw);
                abort_unless($image !== false, 422, '图片内容无法读取');
                imagesavealpha($image, true);
                $jpeg = $size[2] === IMAGETYPE_JPEG;
                ob_start();
                try {
                    $ok = $jpeg ? imagejpeg($image, null, 88) : imagepng($image, null, 6);
                    $clean = ob_get_contents();
                } finally {
                    ob_end_clean();
                }
                abort_unless($ok && is_string($clean) && strlen($clean) <= 3145728, 422, '图片过大，请压缩后上传');
                $images[] = ['id' => bin2hex(random_bytes(16)), 'mime' => $jpeg ? 'image/jpeg' : 'image/png',
                    'width' => $size[0], 'height' => $size[1], 'bytes' => strlen($clean), 'content' => $clean];
            } catch (HttpException $error) {
                throw $error;
            } catch (\Throwable $error) {
                abort(422, '图片内容无法读取');
            } finally {
                unset($image);
                restore_error_handler();
            }
        }
        return $images;
    }

    public function path(int $ticketId, string $imageId): string
    {
        abort_unless($ticketId > 0 && preg_match('/\A[a-f0-9]{32}\z/D', $imageId), 404);
        return storage_path('app/ticket-images/' . $ticketId . '/' . $imageId);
    }

    public function store(int $ticketId, array $images): array
    {
        $stored = [];
        try {
            foreach ($images as $image) {
                $path = $this->path($ticketId, $image['id']);
                File::ensureDirectoryExists(dirname($path), 0700, true);
                if (file_put_contents($path, $image['content'], LOCK_EX) !== strlen($image['content'])) {
                    @unlink($path);
                    throw new \RuntimeException('Ticket image storage failed');
                }
                @chmod($path, 0600);
                unset($image['content']);
                $stored[] = $image;
            }
        } catch (\Throwable $error) {
            $this->remove($ticketId, $stored);
            throw $error;
        }
        return $stored;
    }

    public function remove(int $ticketId, array $images): void
    {
        foreach ($images as $image) {
            @unlink($this->path($ticketId, $image['id']));
        }
    }
}
