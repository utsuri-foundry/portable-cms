<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\ApplicationFactory;
use Utsuri\PortableCms\Conventional\Content\ProfilePackage;
use Utsuri\PortableCms\Conventional\Http\Request;
use Utsuri\PortableCms\Conventional\Http\RequestBodyTooLarge;
use Utsuri\PortableCms\Conventional\Http\Response;
use Utsuri\PortableCms\Conventional\Http\SecurityHeaders;
use Utsuri\PortableCms\Conventional\Media\MediaContract;
use Utsuri\PortableCms\Conventional\RequestWake;
use Utsuri\PortableCms\Conventional\RuntimeConfiguration;
use Utsuri\PortableCms\Conventional\View\AdminAssets;
use Utsuri\PortableCms\Conventional\View\Pages;

$repository = dirname(__DIR__, 2);
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = parse_url($uri, PHP_URL_PATH);
// Administration files are served from their sources as the bundle writes them, with the version
// the pages carry, so editing a source gives the next page load new addresses. Only the classes
// that serve them are loaded, so a page's modules arrive as quickly as static files.
foreach (['host-io.php', 'content/profile.php', 'compiler/asset-version.php', 'view/admin-assets.php'] as $source) {
    require_once $repository . '/engine/src/cms/conventional/' . $source;
}
$asset = is_string($path) && str_starts_with($path, '/assets/') ? substr($path, strlen('/assets/')) : '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset(AdminAssets::FILES[$asset])) {
    header('Content-Type: ' . AdminAssets::FILES[$asset]);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo AdminAssets::served($asset, AdminAssets::version());
    return;
}

require_once $repository . '/engine/src/cms/conventional/bootstrap.php';
$configurationPath = getenv('CMS_CONFIG');
$profileRoot = getenv('CMS_PROFILE_ROOT');
try {
    if (!is_string($configurationPath) || !is_string($profileRoot)) {
        throw new RuntimeException('Local CMS environment is unavailable');
    }
    $configuration = RuntimeConfiguration::load($configurationPath);
    $profile = ProfilePackage::load($profileRoot)->manifest;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && is_string($path)) {
        $package = ProfilePackage::load($profileRoot);
        foreach ($profile->assets as $asset) {
            if ($asset->mime === 'font/woff2' && $path === '/' . $asset->path) {
                header('Content-Type: font/woff2');
                header('Cache-Control: no-store');
                header('X-Content-Type-Options: nosniff');
                readfile($package->assetPath($asset->path));
                return;
            }
        }
    }
    $application = ApplicationFactory::identity($configuration, $profile);
    try {
        $request = Request::fromGlobals(4_194_304, MediaContract::PART_BYTES);
        $response = $application->handle($request);
    } catch (RequestBodyTooLarge) {
        $correlationId = bin2hex(random_bytes(12));
        $response = SecurityHeaders::apply(
            new Response(413, Pages::error(413, $correlationId)),
            $correlationId,
            insecureLoopback: true,
        );
    }
    // The built-in server cannot answer first and work after (PostResponse finds no mechanism), like CGI hosts.
    $wake = RequestWake::plan($configuration, $request ?? null, $response, isset($request) && $application->queuedMedia());
    $response = $wake->beforeResponse($configuration, $response);
    $response->send();
} catch (Throwable) {
    $correlationId = bin2hex(random_bytes(12));
    SecurityHeaders::apply(
        new Response(503, Pages::error(503, $correlationId)),
        $correlationId,
        insecureLoopback: true,
    )->send();
}
