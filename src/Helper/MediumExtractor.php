<?php

namespace Wallabag\Helper;

use Graby\Graby;
use Masterminds\HTML5;

class MediumExtractor
{
    private PublicHttpClient $http;

    public function __construct(PublicHttpClient $http)
    {
        $this->http = $http;
    }

    /** Only an explicit publication credit can identify an existing article. Never fetch this link. */
    public static function originalUrl(string $feedHtml): ?string
    {
        $doc = self::parseBody($feedHtml);
        $credit = (new \DOMXPath($doc))->query('//body/p[last()]')->item(0);
        if (!$credit || !preg_match('/^Originally published (?:at|on)\s+/iu', trim($credit->textContent))) {
            return null;
        }
        $links = $credit->getElementsByTagName('a');
        if (1 !== $links->length) {
            return null;
        }
        $url = trim($links->item(0)->getAttribute('href'));
        $parts = parse_url($url);
        if (!filter_var($url, \FILTER_VALIDATE_URL) || 'https' !== ($parts['scheme'] ?? null)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        return PublicHttpClient::normalize($url, $url);
    }

    public function extract(string $url, ?string $feedHtml = null): array
    {
        if (!SpecialGrabbers::mediumUrl($url)) {
            throw new \InvalidArgumentException('Not a supported Medium story URL.');
        }
        try {
            [$content, $source] = $this->fetchPublicContent($url, $feedHtml);
            $doc = self::parseBody($content['html']);
            $xpath = new \DOMXPath($doc);
            foreach ($xpath->query('//img|//video|//audio|//source|//iframe|//object|//embed|//script|//style|//form|//svg|//link|//meta|//base') as $node) {
                $node->parentNode->removeChild($node);
            }
            $body = $doc->getElementsByTagName('body')->item(0);
            if (!$body || '' === trim($body->textContent)) {
                throw new \RuntimeException('No public readable body.');
            }
            $html = '';
            foreach ($body->childNodes as $node) {
                $html .= $doc->saveHTML($node);
            }
            $content['html'] = '<p><strong>' . $source . '; completeness unverified.</strong> Only text returned publicly by Medium is saved. Membership-only, truncated or missing sections are not captured. Media are omitted and are not downloaded. Verify the original.</p>' . $html . '<p><a rel="noreferrer noopener" href="' . htmlspecialchars($content['url'], \ENT_QUOTES, 'UTF-8') . '">Original Medium story</a></p>';
            $content['image'] = null;
            $content['headers'] = ['content-type' => 'text/html'];
            $content['status'] = 206;

            return $content;
        } catch (\Throwable $e) {
            return ['title' => 'Medium capture unavailable', 'url' => $url, 'status' => 502, 'html' => '<p><strong>Medium capture unavailable.</strong> The public response could not be extracted. This is a bookmark, not a captured story. No mirror or access restrictions were bypassed.</p>'];
        }
    }

    private function fetchPublicContent(string $url, ?string $feedHtml): array
    {
        try {
            $response = $this->http->get($url);
        } catch (\RuntimeException $e) {
            if (403 !== $e->getCode() || !$feedHtml) {
                throw $e;
            }

            return [['title' => 'Medium story', 'url' => $url, 'html' => $feedHtml], 'Public Medium RSS snapshot'];
        }
        $graby = new Graby(['singlepage' => false, 'multipage' => false]);
        $graby->setContentAsPrefetched($response['body']);
        $content = $graby->fetchContent($response['url']);
        if (empty($content['html']) || $content['html'] === $graby->getConfig('error_message')) {
            throw new \RuntimeException('No public readable body.');
        }
        $content['url'] = $response['url'];

        return [$content, 'Public Medium snapshot'];
    }

    private static function parseBody(string $html): \DOMDocument
    {
        return (new HTML5(['disable_html_ns' => true]))->loadHTML('<body>' . $html . '</body>');
    }
}
