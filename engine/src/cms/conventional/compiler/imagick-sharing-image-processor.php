<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Compiler;

/**
 * Build-only effect adapter. Input is a frozen display derivative, never an original. With a
 * private cache, an image already drawn from the same source bytes by the same processor is
 * kept and read again instead of being drawn for every build.
 */
final class ImagickSharingImageProcessor implements SharingImageProcessor
{
    public function __construct(private readonly ?string $cacheRoot = null)
    {
        if ($cacheRoot !== null && (!str_starts_with($cacheRoot, DIRECTORY_SEPARATOR) || is_link($cacheRoot))) {
            throw new \InvalidArgumentException('Sharing image cache is unsafe');
        }
    }

    public function process(FrozenMedia $source, string $verifiedPath): SharingImageOutput
    {
        $cache = $this->cache();
        $kept = $cache === null ? null : $cache . '/' . $source->checksum . '.jpg';
        if ($kept !== null && !is_link($kept) && is_file($kept)) {
            $bytes = \Utsuri\PortableCms\Conventional\HostIo::attempt(fn() => file_get_contents($kept))->value;
            if (is_string($bytes) && $bytes !== '' && strlen($bytes) <= 10 * 1024 * 1024) {
                return new SharingImageOutput(new SharingImage($source->id, $source->checksum, hash('sha256', $bytes), strlen($bytes), self::version()), $bytes);
            }
        }
        $output = $this->draw($source, $verifiedPath);
        if ($kept !== null && $cache !== null) {
            $temporary = \Utsuri\PortableCms\Conventional\HostIo::attempt(fn() => tempnam($cache, '.s'))->value;
            if (is_string($temporary) && \Utsuri\PortableCms\Conventional\HostIo::attempt(fn() => file_put_contents($temporary, $output->bytes))->value === strlen($output->bytes)) {
                \Utsuri\PortableCms\Conventional\HostIo::attempt(fn() => rename($temporary, $kept));
            }
            if (is_string($temporary) && is_file($temporary)) {
                \Utsuri\PortableCms\Conventional\HostIo::cleanup(fn() => unlink($temporary));
            }
        }
        return $output;
    }

    public function cached(FrozenMedia $source): bool
    {
        $cache = $this->cache();
        return $cache !== null && is_file($cache . '/' . $source->checksum . '.jpg');
    }

    /**
     * Keeps only the images of these source checksums drawn by the current processor.
     * @param array<string, true> $checksums
     */
    public function retain(array $checksums): void
    {
        $cache = $this->cache();
        if ($cache === null) {
            return;
        }
        foreach (new \DirectoryIterator((string) $this->cacheRoot) as $version) {
            $path = $version->getPathname();
            if ($version->isDot() || $version->isLink() || !$version->isDir()) {
                continue;
            }
            foreach (new \DirectoryIterator($path) as $entry) {
                if (!$entry->isDot() && !$entry->isDir() && ($path !== $cache || !isset($checksums[$entry->getBasename('.jpg')]))) {
                    $file = $entry->getPathname();
                    \Utsuri\PortableCms\Conventional\HostIo::cleanup(fn() => unlink($file));
                }
            }
            if ($path !== $cache) {
                \Utsuri\PortableCms\Conventional\HostIo::cleanup(fn() => rmdir($path));
            }
        }
    }

    /** The cache of the installed processor's images, created on first use. */
    private function cache(): ?string
    {
        if ($this->cacheRoot === null || !extension_loaded('imagick')) {
            return null;
        }
        $directory = $this->cacheRoot . '/' . hash('sha256', self::version());
        foreach ([$this->cacheRoot, $directory] as $path) {
            if (is_link($path)) {
                throw new \RuntimeException('Sharing image cache is unsafe');
            }
            if (!is_dir($path) && !\Utsuri\PortableCms\Conventional\HostIo::attempt(fn() => mkdir($path, 0700, true))->value && !is_dir($path)) {
                return null;
            }
        }
        return $directory;
    }

    private static function version(): string
    {
        return substr(\Imagick::getVersion()['versionString'], 0, 180);
    }

    private function draw(FrozenMedia $source, string $verifiedPath): SharingImageOutput
    {
        if (!extension_loaded('imagick') || !in_array($source->mime, ['image/webp', 'image/jpeg', 'image/png'], true)
            || !str_starts_with($source->variant, 'display_')
            || $source->byteSize < 1 || $source->byteSize > 10 * 1024 * 1024
            || is_link($verifiedPath) || !is_file($verifiedPath)
            || filesize($verifiedPath) !== $source->byteSize
            || hash_file('sha256', $verifiedPath) !== $source->checksum) {
            throw new \InvalidArgumentException('Sharing source is unavailable or differs from frozen display media');
        }
        $limits = [\Imagick::RESOURCETYPE_MEMORY => 256 * 1024 * 1024,
            \Imagick::RESOURCETYPE_MAP => 512 * 1024 * 1024,
            \Imagick::RESOURCETYPE_DISK => 1024 * 1024 * 1024,
            \Imagick::RESOURCETYPE_AREA => 25_000_000,
            \Imagick::RESOURCETYPE_THREAD => 1, \Imagick::RESOURCETYPE_TIME => 45];
        $previous = [];
        $probe = new \Imagick();
        $image = new \Imagick();
        $canvas = new \Imagick();
        try {
            foreach ($limits as $kind => $limit) {
                $previous[$kind] = \Imagick::getResourceLimit($kind);
                if (!\Imagick::setResourceLimit($kind, $previous[$kind] > 0 ? min($limit, $previous[$kind]) : $limit)) {
                    throw new \RuntimeException('Sharing image resource limits could not be applied');
                }
            }
            $probe->pingImage($verifiedPath);
            $width = $probe->getImageWidth();
            $height = $probe->getImageHeight();
            if ($probe->getNumberImages() !== 1 || $width < 1 || $height < 1
                || $width > 20_000 || $height > 20_000 || $width * $height > 25_000_000
                || $source->width !== $width || $source->height !== $height
                || 'image/' . strtolower($probe->getImageFormat()) !== $source->mime) {
                throw new \InvalidArgumentException('Sharing source dimensions or raster format are invalid');
            }
            $image->readImage($verifiedPath);
            $image->transformImageColorspace(\Imagick::COLORSPACE_SRGB);
            $image->stripImage();
            $scale = min(1, 1200 / $width, 630 / $height);
            $targetWidth = max(1, (int) round($width * $scale));
            $targetHeight = max(1, (int) round($height * $scale));
            if ($scale < 1) {
                $image->resizeImage($targetWidth, $targetHeight, \Imagick::FILTER_LANCZOS, 1);
            }
            $image->setImagePage(0, 0, 0, 0);
            $canvas->newImage(1200, 630, new \ImagickPixel('white'));
            $canvas->setImageColorspace(\Imagick::COLORSPACE_SRGB);
            $canvas->compositeImage($image, \Imagick::COMPOSITE_OVER, (int) floor((1200 - $targetWidth) / 2), (int) floor((630 - $targetHeight) / 2));
            $canvas->setImageFormat('jpeg');
            $canvas->setImageCompressionQuality(82);
            $canvas->stripImage();
            $bytes = $canvas->getImageBlob();
            return new SharingImageOutput(new SharingImage($source->id, $source->checksum, hash('sha256', $bytes), strlen($bytes), self::version()), $bytes);
        } finally {
            $probe->clear();
            $image->clear();
            $canvas->clear();
            foreach ($previous as $kind => $limit) {
                if (!\Imagick::setResourceLimit($kind, $limit)) {
                    throw new \RuntimeException('Sharing image resource limits could not be restored');
                }
            }
        }
    }
}
