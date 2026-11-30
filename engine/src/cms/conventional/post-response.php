<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional;

use Closure;

/**
 * Whether this request can finish its response and keep working, and how. It is the one place the
 * engine asks: the compatibility report, the media wake mode, and through it exact previews,
 * holding builds and publication batches all follow its answer, and the web entry point finishes
 * through it.
 *
 * - fastcgi: PHP-FPM's fastcgi_finish_request().
 * - litespeed: LiteSpeed's LSAPI litespeed_finish_request(), PHP 7.2.18 and later.
 * - none: CGI, the built-in server and other SAPIs, or a host that disables both functions.
 *
 * Both functions end every output buffer, send the headers and the rest of the body, and close the
 * connection to the web server, so the browser has its whole answer while the script goes on. PHP's
 * own time limit keeps counting after either. LiteSpeed also kills a PHP process whose client leaves
 * before the response is finished, whatever ignore_user_abort() says; work that starts after
 * finishing is past that point, and a process stopped anyway leaves its leases to the scheduled worker.
 */
final readonly class PostResponse
{
    public const FASTCGI = 'fastcgi';
    public const LITESPEED = 'litespeed';
    public const NONE = 'none';

    /** The function behind each mechanism, in the order the engine prefers them. */
    private const FUNCTIONS = [self::FASTCGI => 'fastcgi_finish_request', self::LITESPEED => 'litespeed_finish_request'];

    /** @param null|Closure(): bool $finish */
    private function __construct(
        public string $mechanism,
        private ?Closure $finish,
    ) {}

    /** This PHP's mechanism. A function named in disable_functions does not exist. */
    public static function runtime(): self
    {
        return self::detect(static fn(string $function): bool => function_exists($function));
    }

    /**
     * The first mechanism whose function exists.
     *
     * @param Closure(string): bool $exists Whether a function of this name exists.
     * @param null|Closure(string): bool $call Calls the function of this name; tests replace the real call.
     */
    public static function detect(Closure $exists, ?Closure $call = null): self
    {
        foreach (self::FUNCTIONS as $mechanism => $function) {
            if ($exists($function)) {
                return new self($mechanism, $call === null ? self::call($mechanism) : static fn(): bool => $call($function));
            }
        }
        return new self(self::NONE, null);
    }

    public function available(): bool
    {
        return $this->finish !== null;
    }

    /**
     * Sends what remains of the response and ends it for the browser; the script continues. Without a
     * mechanism nothing is finished and the browser waits for the script to end.
     */
    public function finish(): bool
    {
        return $this->finish !== null && ($this->finish)();
    }

    /** @return Closure(): bool */
    private static function call(string $mechanism): Closure
    {
        return $mechanism === self::FASTCGI
            ? static fn(): bool => fastcgi_finish_request()
            : static fn(): bool => litespeed_finish_request();
    }
}
