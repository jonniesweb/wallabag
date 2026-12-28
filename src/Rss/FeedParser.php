<?php

namespace Wallabag\Rss;

use Wallabag\Helper\PublicHttpClient;
use Wallabag\Helper\SpecialGrabbers;

class FeedParser
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    public function parse(string $xml, string $base, int $limit): array
    {
        if ('' === trim($xml)) {
            throw new \RuntimeException('Empty RSS/Atom feed.');
        }
        if (\strlen($xml) > self::MAX_BYTES) {
            throw new \RuntimeException('Feed exceeds size limit or contains a forbidden DTD/entity.');
        }
        $doc = new \DOMDocument();
        // Never load a DTD or substitute entities. Inspect the parsed document,
        // not literal declaration examples inside CDATA, comments or text.
        $doc->resolveExternals = false;
        $doc->substituteEntities = false;
        $doc->validateOnParse = false;
        $previous = libxml_use_internal_errors(true);
        try {
            $ok = $doc->loadXML($xml, \LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (null !== $doc->doctype) {
            throw new \RuntimeException('Feed exceeds size limit or contains a forbidden DTD/entity.');
        }
        if (!$ok || !$doc->documentElement || !\in_array($doc->documentElement->localName, ['rss', 'feed', 'RDF'], true)) {
            throw new \RuntimeException('Invalid RSS/Atom feed.');
        }
        $xp = new \DOMXPath($doc);
        $nodes = $xp->query('/*[local-name()="rss"]/*[local-name()="channel"]/*[local-name()="item"] | /*[local-name()="feed"]/*[local-name()="entry"] | /*[local-name()="RDF"]/*[local-name()="item"]');
        $items = [];
        $idPositions = [];
        $host = strtolower(parse_url($base, \PHP_URL_HOST) ?? '');
        $mediumFeed = 'https' === parse_url($base, \PHP_URL_SCHEME) && ('medium.com' === $host || str_ends_with($host, '.medium.com'));
        foreach ($nodes as $node) {
            $atom = 'entry' === $node->localName;
            $idNodes = $xp->query('./*[local-name()="' . ($atom ? 'id' : 'guid') . '"]', $node);
            $id = 1 === $idNodes->length ? trim($idNodes->item(0)->textContent) : '';
            $idHash = '' === $id ? null : hash('sha256', $id);
            // A publisher may reuse an ID, even outside the import window. Use URLs for all such items.
            if (null !== $idHash && isset($idPositions[$idHash])) {
                $items[$idPositions[$idHash]]['item_id_hash'] = null;
                $idHash = null;
            }
            if (\count($items) >= $limit) {
                continue;
            }
            $text = static function (string $name) use ($xp, $node): string {
                return trim($xp->evaluate('string(./*[local-name()="' . $name . '"][1])', $node));
            };
            $linkNode = $xp->query('./*[local-name()="link"][1]', $node)->item(0);
            $url = $text('link');
            if ($atom) {
                $linkNode = $xp->query('./*[local-name()="link" and (not(@rel) or @rel="alternate")][1]', $node)->item(0);
                $url = $linkNode ? $linkNode->getAttribute('href') : '';
            }
            if (!$url) {
                continue;
            }
            $itemBase = $base;
            // XML base is inherited, from document to entry to link.
            $ancestors = [];
            for ($ancestor = $linkNode ?: $node; $ancestor instanceof \DOMElement; $ancestor = $ancestor->parentNode) {
                array_unshift($ancestors, $ancestor);
            }
            foreach ($ancestors as $ancestor) {
                if ($ancestor->hasAttributeNS('http://www.w3.org/XML/1998/namespace', 'base')) {
                    $itemBase = PublicHttpClient::normalize($itemBase, $ancestor->getAttributeNS('http://www.w3.org/XML/1998/namespace', 'base'));
                }
            }
            $tags = [];
            foreach ($xp->query('./*[local-name()="category"]', $node) as $category) {
                $tags[] = $category->getAttribute('term') ?: trim($category->textContent);
            }
            $date = $text('pubDate') ?: $text('published') ?: $text('updated') ?: $text('date');
            if (null !== $idHash) {
                $idPositions[$idHash] = \count($items);
            }
            $url = PublicHttpClient::normalize($itemBase, $url);
            $item = [
                'url' => $url,
                'item_id_hash' => $idHash,
                'title' => $text('title'),
                'tags' => array_filter($tags),
                'date' => $date,
            ];
            if ($mediumFeed && !$atom && SpecialGrabbers::mediumUrl($url)) {
                $body = $node->getElementsByTagNameNS('http://purl.org/rss/1.0/modules/content/', 'encoded')->item(0);
                if ($body && \strlen($body->textContent) <= PublicHttpClient::DEFAULT_MAX_BYTES) {
                    $item['medium_html'] = trim($body->textContent);
                }
            }
            $items[] = $item;
        }

        return $items;
    }
}
