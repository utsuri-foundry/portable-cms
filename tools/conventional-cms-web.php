<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\ApplicationFactory;
use Utsuri\PortableCms\Conventional\Http\InvalidRequestBody;
use Utsuri\PortableCms\Conventional\Http\Request;
use Utsuri\PortableCms\Conventional\Http\RequestBodyTooLarge;
use Utsuri\PortableCms\Conventional\Http\Response;
use Utsuri\PortableCms\Conventional\Http\SecurityHeaders;
use Utsuri\PortableCms\Conventional\Media\MediaContract;
use Utsuri\PortableCms\Conventional\Media\MediaWake;
use Utsuri\PortableCms\Conventional\PostResponse;
use Utsuri\PortableCms\Conventional\RequestWake;
use Utsuri\PortableCms\Conventional\RuntimeConfiguration;
use Utsuri\PortableCms\Conventional\View\Pages;

require_once dirname(__DIR__) . '/engine/src/cms/conventional/bootstrap.php';

$configPath = getenv('CMS_CONFIG');
try {
    if (!is_string($configPath) || $configPath === '') {
        throw new RuntimeException('CMS configuration path is unavailable');
    }
    $runtimeLease ??= \Utsuri\PortableCms\Conventional\Upgrade\RuntimeLease::guard($configPath, dirname(__DIR__));
    $configuration = RuntimeConfiguration::load(
        $configPath,
        is_string($_SERVER['DOCUMENT_ROOT'] ?? null) ? $_SERVER['DOCUMENT_ROOT'] : null,
    );
    // The stable dispatcher holds the runtime lease and supplies this selected release.
    $releaseId = isset($active) ? ($active['releaseId'] ?? null) : 'initial';
    if (!is_string($releaseId) || preg_match('/\A(?:initial|[a-f0-9]{64})\z/', $releaseId) !== 1) {
        throw new RuntimeException('Installed release identity is invalid');
    }
    $application = ApplicationFactory::identity($configuration, installedReleaseId: $releaseId);
    try {
        $request = Request::fromGlobals(4_194_304, MediaContract::PART_BYTES);
        $response = $application->handle($request);
    } catch (RequestBodyTooLarge) {
        $correlationId = bin2hex(random_bytes(12));
        $response = SecurityHeaders::apply(
            new Response(413, Pages::error(413, $correlationId)),
            $correlationId,
        );
    } catch (InvalidRequestBody) {
        $correlationId = bin2hex(random_bytes(12));
        $response = SecurityHeaders::apply(new Response(400, Pages::error(400, $correlationId)), $correlationId);
    }
    // One answer for this request: whether and how PHP finishes the response and keeps working.
    $postResponse = PostResponse::runtime();
    $wake = RequestWake::plan($configuration, $request ?? null, $response, isset($request) && $application->queuedMedia(), MediaWake::runtime($postResponse));
    $response = $wake->beforeResponse($configuration, $response);
    if (!$wake->afterResponse()) {
        $response->emit();
    }
    $response->send();
    $postResponse->finish();
    ignore_user_abort(true);
    $wake->run($configuration);
    exit;
} catch (Throwable) {
    $correlationId = bin2hex(random_bytes(12));
    SecurityHeaders::apply(
        new Response(503, Pages::error(503, $correlationId)),
        $correlationId,
    )->emit();
}
