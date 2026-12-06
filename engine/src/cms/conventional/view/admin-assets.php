<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\View;

use Utsuri\PortableCms\Conventional\Compiler\AssetVersion;
use Utsuri\PortableCms\Conventional\Content\ProfileManifest;
use Utsuri\PortableCms\Conventional\HostIo;

/**
 * The engine's own administration files served under `/assets/`, and the one version that every
 * reference to them carries as `?v=`: in pages, in module imports and in stylesheets. A host that
 * caches static files for a long time, whatever the release's rules say, then still gives an
 * editor the files of the engine that renders the page, and a module imported by two others
 * stays one module because every reference names it with the same address.
 *
 * The version digests the engine version and the bytes of every file in the engine's client
 * directory, so it changes whenever a served file changes and with every engine release (which
 * also covers a change in how the files are served), and no release has to remember to raise it.
 * It is a digest, so the engine version itself stays off anonymous pages. The bundle build writes
 * it beside the runtime once; a source checkout computes it from its files.
 */
final class AdminAssets
{
    /** Every engine file the administration serves under `/assets/`, by name, with its media type. */
    public const FILES = [
        'admin.css' => 'text/css; charset=utf-8',
        'admin-shell.js' => 'text/javascript; charset=utf-8',
        'admin-start.js' => 'text/javascript; charset=utf-8',
        'composition-editor.js' => 'text/javascript; charset=utf-8',
        'composition-model.js' => 'text/javascript; charset=utf-8',
        'editorial-form.js' => 'text/javascript; charset=utf-8',
        'focal-point.css' => 'text/css; charset=utf-8',
        'focal-point.js' => 'text/javascript; charset=utf-8',
        'group-rows.js' => 'text/javascript; charset=utf-8',
        'groups.css' => 'text/css; charset=utf-8',
        'live-preview.css' => 'text/css; charset=utf-8',
        'live-preview.js' => 'text/javascript; charset=utf-8',
        'live-preview-missing.js' => 'text/javascript; charset=utf-8',
        'live-vimeo.js' => 'text/javascript; charset=utf-8',
        'media-descriptions.js' => 'text/javascript; charset=utf-8',
        'media-descriptions-model.js' => 'text/javascript; charset=utf-8',
        'messages.js' => 'text/javascript; charset=utf-8',
        'preview-cleanup.css' => 'text/css; charset=utf-8',
        'preview-cleanup.js' => 'text/javascript; charset=utf-8',
        'preview-share.css' => 'text/css; charset=utf-8',
        'preview-share.js' => 'text/javascript; charset=utf-8',
        'preview-vimeo.js' => 'text/javascript; charset=utf-8',
        'record-autosave.js' => 'text/javascript; charset=utf-8',
        'record-keeper.js' => 'text/javascript; charset=utf-8',
        'record-refusals.js' => 'text/javascript; charset=utf-8',
        'resumable-upload.js' => 'text/javascript; charset=utf-8',
        'rich-text-clipboard.js' => 'text/javascript; charset=utf-8',
        'rich-text-editor.js' => 'text/javascript; charset=utf-8',
        'rich-text-history.js' => 'text/javascript; charset=utf-8',
        'rich-text-model.js' => 'text/javascript; charset=utf-8',
        'rich-text-preview.js' => 'text/javascript; charset=utf-8',
        'rich-text-selection.js' => 'text/javascript; charset=utf-8',
        'rich-text-surface.js' => 'text/javascript; charset=utf-8',
        'slug-fields.js' => 'text/javascript; charset=utf-8',
        'taxonomy-picker.js' => 'text/javascript; charset=utf-8',
        'video-previews.css' => 'text/css; charset=utf-8',
        'video-previews.js' => 'text/javascript; charset=utf-8',
        'vimeo-player.js' => 'text/javascript; charset=utf-8',
    ];

    /** The live preview bridge, served by the preview's token path beside the pages it reports on. */
    public const BRIDGE = 'live-preview-bridge.js';

    /** Written beside `engine-version.json` by the bundle build, from the same files it bundles. */
    public const VERSION_FILE = 'admin-assets.json';

    /** The version of the files this process serves; they do not change while it runs. */
    private static ?string $current = null;

    /** The version every administration reference carries in this runtime. */
    public static function version(): string
    {
        return self::$current ??= self::installed(self::runtime()) ?? self::of(self::directory());
    }

    /** The root that holds the engine and its vendor directory: a bundle's private runtime, or a source checkout. */
    public static function runtime(): string
    {
        return dirname(__DIR__, 5);
    }

    /** The engine's client directory, which holds the sources of every file listed here. */
    public static function directory(): string
    {
        return dirname(__DIR__) . '/client';
    }

    /** The version of a client directory's files for one engine version. */
    public static function of(string $directory, string $engineVersion = ProfileManifest::ENGINE_VERSION): string
    {
        $names = HostIo::attempt(static fn() => scandir($directory))->value;
        if (!is_array($names)) {
            throw new \RuntimeException('Administration assets are unavailable');
        }
        $lines = ['portable-cms-admin-assets-1', $engineVersion];
        foreach ($names as $name) {
            if (is_file($directory . '/' . $name)) {
                $lines[] = $name . ' ' . self::digest($directory . '/' . $name);
            }
        }
        return substr(hash('sha256', implode("\n", $lines)), 0, 12);
    }

    /** The version a bundle build recorded for a runtime, or null in a source checkout. */
    public static function installed(string $runtime): ?string
    {
        $path = $runtime . '/' . self::VERSION_FILE;
        if (!is_file($path)) {
            return null;
        }
        $document = json_decode((string) HostIo::attempt(static fn() => file_get_contents($path))->value, true);
        $version = is_array($document) ? ($document['version'] ?? null) : null;
        if (!is_string($version) || preg_match('/\A[a-f0-9]{12}\z/', $version) !== 1) {
            throw new \RuntimeException('Recorded administration asset version is invalid');
        }
        return $version;
    }

    /** The document the bundle build records for a version. */
    public static function document(string $version): string
    {
        return json_encode(['version' => $version], JSON_THROW_ON_ERROR) . "\n";
    }

    /** The address of a served file with this runtime's version. */
    public static function url(string $name): string
    {
        if (!isset(self::FILES[$name])) {
            throw new \InvalidArgumentException('Unknown administration asset');
        }
        return '/assets/' . $name . '?v=' . self::version();
    }

    /**
     * The bytes served for a file: its source with each relative module import, and each
     * stylesheet url() and @import, carrying the version.
     */
    public static function served(string $name, string $version, ?string $directory = null): string
    {
        $mime = self::FILES[$name] ?? throw new \InvalidArgumentException('Unknown administration asset');
        $source = HostIo::attempt(static fn() => file_get_contents(($directory ?? self::directory()) . '/' . $name))->value;
        if (!is_string($source)) {
            throw new \RuntimeException('Administration asset is unavailable');
        }
        return str_starts_with($mime, 'text/css')
            ? AssetVersion::css($source, 'assets/' . $name, $version)
            : AssetVersion::js($source, 'assets/' . $name, $version);
    }

    private static function digest(string $path): string
    {
        $digest = HostIo::attempt(static fn() => hash_file('sha256', $path))->value;
        if (!is_string($digest)) {
            throw new \RuntimeException('Administration asset is unavailable');
        }
        return $digest;
    }
}
