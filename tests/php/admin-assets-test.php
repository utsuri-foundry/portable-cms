<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Content\ProfileManifest;
use Utsuri\PortableCms\Conventional\View\AdminAssets;

/** @return list<array{0: string, 1: string}> Each relative specifier a served module imports, with the keyword before it. */
function adminAssetImports(string $js): array
{
    preg_match_all('#(\bfrom\s*|\bimport\s*\(\s*|\bimport\s+)(["\'])(\.{1,2}/[^"\'\s]+)\2#', $js, $matches, PREG_SET_ORDER);
    return array_map(static fn(array $match): array => [$match[1], $match[3]], $matches);
}

function adminAssetsCopy(string $root): string
{
    mkdir($root, 0700, true);
    foreach (scandir(AdminAssets::directory()) ?: [] as $name) {
        if (is_file(AdminAssets::directory() . '/' . $name)) {
            copy(AdminAssets::directory() . '/' . $name, $root . '/' . $name);
        }
    }
    return $root;
}

$tests['administration assets carry one version derived from the engine and every client file'] = static function (): void {
    $version = AdminAssets::version();
    assertTrueValue(preg_match('/\A[a-f0-9]{12}\z/', $version) === 1, 'the version is twelve hex characters');
    assertSameValue($version, AdminAssets::version(), 'the version is stable within a process');
    assertSameValue(realpath(dirname(__DIR__, 2)), realpath(AdminAssets::runtime()), 'the runtime root is where a bundle records the version, beside the engine and its vendor directory');
    assertSameValue($version, AdminAssets::of(AdminAssets::directory()), 'a source checkout computes the version from its client files');
    assertSameValue($version, AdminAssets::of(AdminAssets::directory(), ProfileManifest::ENGINE_VERSION), 'the version belongs to this engine version');
    assertTrueValue($version !== AdminAssets::of(AdminAssets::directory(), '99.0.0'), 'another engine release gives another version, even with equal files');
    assertTrueValue(!str_contains($version, ProfileManifest::ENGINE_VERSION), 'the engine version stays off anonymous pages');

    $root = sys_get_temp_dir() . '/portable-cms-admin-assets-' . bin2hex(random_bytes(6));
    try {
        $copy = adminAssetsCopy($root . '/client');
        assertSameValue($version, AdminAssets::of($copy), 'the version depends on file names and bytes, not on their location');
        file_put_contents($copy . '/messages.js', "\n", FILE_APPEND);
        $changed = AdminAssets::of($copy);
        assertTrueValue($changed !== $version, 'changing one byte of one module changes the version');
        file_put_contents($copy . '/' . AdminAssets::BRIDGE, "\n", FILE_APPEND);
        assertTrueValue(AdminAssets::of($copy) !== $changed, 'the live preview bridge is part of the version');

        assertSameValue(null, AdminAssets::installed($root), 'a runtime without a recorded version computes it');
        file_put_contents($root . '/' . AdminAssets::VERSION_FILE, AdminAssets::document('0123456789ab'));
        assertSameValue('0123456789ab', AdminAssets::installed($root), 'a bundled runtime reads the version its build recorded');
        foreach (['{"version":"0.15.7"}', '{"version":"0123456789AB"}', '{}', 'not json'] as $invalid) {
            file_put_contents($root . '/' . AdminAssets::VERSION_FILE, $invalid);
            $rejected = false;
            try {
                AdminAssets::installed($root);
            } catch (RuntimeException) {
                $rejected = true;
            }
            assertTrueValue($rejected, 'an invalid recorded version fails closed: ' . $invalid);
        }
    } finally {
        foreach (glob($root . '/client/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($root . '/client')) {
            rmdir($root . '/client');
        }
        if (is_file($root . '/' . AdminAssets::VERSION_FILE)) {
            unlink($root . '/' . AdminAssets::VERSION_FILE);
        }
        if (is_dir($root)) {
            rmdir($root);
        }
    }
};

$tests['every served administration file exists and every client file is accounted for'] = static function (): void {
    $client = [];
    foreach (scandir(AdminAssets::directory()) ?: [] as $name) {
        if (is_file(AdminAssets::directory() . '/' . $name)) {
            $client[] = $name;
        }
    }
    foreach (AdminAssets::FILES as $name => $mime) {
        assertTrueValue(in_array($name, $client, true), 'a served file has its source: ' . $name);
        assertSameValue(str_ends_with($name, '.css') ? 'text/css; charset=utf-8' : 'text/javascript; charset=utf-8', $mime, 'a served file has its media type: ' . $name);
    }
    // The bridge has its own token path; the website's Vimeo stylesheet is written by the compiler.
    $unlisted = array_values(array_diff($client, array_keys(AdminAssets::FILES)));
    sort($unlisted);
    assertSameValue([AdminAssets::BRIDGE, 'vimeo-player.css'], $unlisted, 'a new client file is either served under /assets/ or explicitly served elsewhere');
    assertSameValue('/assets/admin.css?v=' . AdminAssets::version(), AdminAssets::url('admin.css'), 'an address names the file and the version');
    $rejected = false;
    try {
        AdminAssets::url('admin.php');
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    assertTrueValue($rejected, 'a page cannot refer to a file the administration does not serve');
};

$tests['served administration modules import each other with the same versioned address'] = static function (): void {
    $version = AdminAssets::version();
    $imported = [];
    foreach (AdminAssets::FILES as $name => $mime) {
        $source = (string) file_get_contents(AdminAssets::directory() . '/' . $name);
        $served = AdminAssets::served($name, $version);
        assertSameValue($source, str_replace('?v=' . $version, '', $served), 'serving only adds the version: ' . $name);
        if (str_ends_with($name, '.css')) {
            assertSameValue(0, preg_match('#url\(\s*["\']?(?!data:|https?:|\#)[^"\')]+|@import#i', $source), 'administration stylesheets name no other file yet; if one does, serving versions it: ' . $name);
            continue;
        }
        foreach (adminAssetImports($source) as [, $specifier]) {
            assertTrueValue(str_starts_with($specifier, './'), 'administration modules import siblings: ' . $name . ' ' . $specifier);
            assertTrueValue(isset(AdminAssets::FILES[substr($specifier, 2)]), 'an imported module is served: ' . $name . ' ' . $specifier);
            $imported[substr($specifier, 2)] = true;
        }
        foreach (adminAssetImports($served) as [, $specifier]) {
            assertTrueValue(str_ends_with($specifier, '?v=' . $version), 'every served import carries the version: ' . $name . ' ' . $specifier);
        }
    }
    assertTrueValue(isset($imported['messages.js'], $imported['record-keeper.js'], $imported['rich-text-preview.js']), 'shared modules are imported by several islands, all with one address');

    $js = "import { a } from './a.js';\nexport * from \"../assets/b.js\";\nconst c = await import(\"./c.js\");\nimport \"./d.css\";\nimport x from \"https://example.test/x.js\";\nconst s = \"./not-an-import.js\";";
    $root = sys_get_temp_dir() . '/portable-cms-admin-served-' . bin2hex(random_bytes(6));
    mkdir($root, 0700);
    try {
        file_put_contents($root . '/admin-shell.js', $js);
        file_put_contents($root . '/admin.css', '@import "./base.css"; .a { background: url(./mark.svg#x) } .b { background: url(data:image/svg+xml,x) }');
        assertSameValue(
            "import { a } from './a.js?v=abc';\nexport * from \"../assets/b.js?v=abc\";\nconst c = await import(\"./c.js?v=abc\");\nimport \"./d.css?v=abc\";\nimport x from \"https://example.test/x.js\";\nconst s = \"./not-an-import.js\";",
            AdminAssets::served('admin-shell.js', 'abc', $root),
            'static, re-exported and dynamic imports carry the version; other strings and other origins keep theirs',
        );
        assertSameValue('@import "./base.css?v=abc"; .a { background: url(./mark.svg?v=abc#x) } .b { background: url(data:image/svg+xml,x) }', AdminAssets::served('admin.css', 'abc', $root), 'stylesheet imports and files carry the version');
    } finally {
        array_map('unlink', glob($root . '/*') ?: []);
        rmdir($root);
    }
};

$tests['engine pages refer to administration files only through their versioned addresses'] = static function (): void {
    $engine = dirname(__DIR__, 2) . '/engine/src/cms/conventional';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($engine, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->isFile() && $file->getExtension() === 'php' && !str_starts_with($file->getPathname(), $engine . '/compiler/')) {
            $source = (string) file_get_contents($file->getPathname());
            assertSameValue(0, preg_match('#["\']/assets/[A-Za-z0-9._-]#', $source), 'no hand-written administration asset address: ' . substr($file->getPathname(), strlen($engine) + 1));
        }
    }
};
