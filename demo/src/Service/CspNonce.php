<?php

declare(strict_types=1);

namespace App\Service;

use Twig\Attribute\AsTwigFunction;

/**
 * The per-request nonce of the Content-Security-Policy: the one value that lets the importmap and the theme script run without
 * 'unsafe-inline'. The same nonce is in the templates (csp_nonce(), the csp-nonce meta tag Turbo copies onto the scripts and styles it adds)
 * and in the header (App\EventListener\ContentSecurityPolicy). PHP-FPM builds the container for every request, so a nonce never repeats.
 */
final class CspNonce
{
    private ?string $value = null;

    #[AsTwigFunction('csp_nonce')]
    public function value(): string
    {
        return $this->value ??= base64_encode(random_bytes(18));
    }

    public function policy(): string
    {
        $nonce = "'nonce-" . $this->value() . "'";

        // "data:" in script-src is for AssetMapper's importmap only: it maps every imported stylesheet to a compiler-generated
        // "data:application/javascript,..." no-op entry (vendor/symfony/asset-mapper/ImportMap/ImportMapRenderer.php) so the module graph
        // resolves without a network request. The content is baked in at build time from our own asset list, never from a request.
        // "data:" in img-src is the inline favicon (base.html.twig).
        return "default-src 'self'; script-src 'self' {$nonce} data:; style-src 'self' {$nonce}; img-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";
    }
}
