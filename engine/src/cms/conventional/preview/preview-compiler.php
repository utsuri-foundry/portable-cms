<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Preview;

interface PreviewCompiler
{
    public function compile(PreviewSnapshot $snapshot, string $outputRoot): PreviewBuild;
}

/**
 * A compiler whose costly, repeatable work (verifying media, drawing images) can be done ahead
 * of the build in bounded steps that later invocations resume.
 */
interface PreparedPreviewCompiler extends PreviewCompiler
{
    /** @param \Closure(): bool $continue Whether there is time for one more step. */
    public function prepare(PreviewSnapshot $snapshot, \Closure $continue): bool;
}
