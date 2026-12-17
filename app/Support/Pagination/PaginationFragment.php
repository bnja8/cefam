<?php
// Propósito: Contiene utilidades compartidas que resuelven una responsabilidad técnica específica.

namespace App\Support\Pagination;

use DOMDocument;
use DOMElement;
use DOMXPath;

class PaginationFragment
{
    public function extract(string $html, string $listingId): ?string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return null;
        }

        $xpath = new DOMXPath($document);
        foreach ($xpath->query('//nav[@data-pagination-listing]') ?: [] as $navigation) {
            if (! $navigation instanceof DOMElement
                || $navigation->getAttribute('data-pagination-listing') !== $listingId) {
                continue;
            }

            for ($container = $navigation->parentNode; $container instanceof DOMElement; $container = $container->parentNode) {
                if ($container->tagName !== 'section' && ! $this->hasCardClass($container)) {
                    continue;
                }

                $container->setAttribute('data-record-list', $listingId);

                return $document->saveHTML($container) ?: null;
            }

            return $document->saveHTML($navigation) ?: null;
        }

        return null;
    }

    private function hasCardClass(DOMElement $element): bool
    {
        return preg_match('/(?:^|\s)card(?:\s|$)/', $element->getAttribute('class')) === 1;
    }
}
