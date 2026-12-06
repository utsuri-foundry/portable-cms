<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Content;

/**
 * Profile API: where the website puts a taxonomy term's own page. A profile's site builder (the object
 * its `src/compiler.php` returns) implements it when its terms have pages, so the administration can
 * say what renaming a term does to its address, and can tell that two labels would share one page.
 * The engine never guesses an address; without this interface it says nothing about addresses.
 */
interface TaxonomyTermAddresses
{
    /**
     * The public path of the page a term with this body has in a language, routed exactly as the
     * website routes it (for example `/tags/kitchen/`), or null when such a term has no page of its
     * own. Terms whose bodies give the same path share that page. Called with saved, typed and
     * not yet created bodies (a new term's ID is 32 zeros); it reads only the body and must not
     * query anything.
     *
     * @param array<string, mixed> $body
     */
    public function taxonomyTermPath(string $typeId, string $recordId, array $body, string $locale): ?string;

    /** Whether the website leads a renamed term's old address to its new one. */
    public function taxonomyTermRedirects(string $typeId): bool;
}
