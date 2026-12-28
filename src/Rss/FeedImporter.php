<?php

namespace Wallabag\Rss;

use Doctrine\ORM\EntityManagerInterface;
use Graby\Graby;
use Masterminds\HTML5;
use Sentry\State\Scope;
use Wallabag\Entity\Entry;
use Wallabag\Entity\RssFeed;
use Wallabag\Entity\RssSeenItem;
use Wallabag\Helper\ContentProxy;
use Wallabag\Helper\MediumExtractor;
use Wallabag\Helper\PublicHttpClient;
use Wallabag\Helper\SpecialGrabbers;
use Wallabag\Helper\TagsAssigner;
use Wallabag\Helper\XPostExtractor;
use Wallabag\Repository\EntryRepository;

class FeedImporter
{
    private EntityManagerInterface $em;
    private PublicHttpClient $http;
    private FeedParser $parser;
    private ContentProxy $content;
    private TagsAssigner $tags;
    private EntryRepository $entries;

    public function __construct(EntityManagerInterface $em, PublicHttpClient $http, FeedParser $parser, ContentProxy $content, TagsAssigner $tags, EntryRepository $entries)
    {
        $this->em = $em;
        $this->http = $http;
        $this->parser = $parser;
        $this->content = $content;
        $this->tags = $tags;
        $this->entries = $entries;
    }

    /** Claim the due time atomically, so concurrent cron runs cannot import the same feed. */
    public function run(RssFeed $feed): bool
    {
        if (!$feed->user->isEnabled()) {
            return false;
        }
        $now = new \DateTime();
        $next = (clone $now)->modify('+30 minutes');
        $meta = $this->em->getClassMetadata(RssFeed::class);
        $table = $this->em->getConnection()->getDatabasePlatform()->quoteIdentifier($meta->getTableName());
        $claimed = $this->em->getConnection()->executeUpdate('UPDATE ' . $table . ' SET next_fetch_at = ? WHERE id = ? AND enabled = ? AND (next_fetch_at IS NULL OR next_fetch_at <= ?)', [$next->format('Y-m-d H:i:s'), $feed->id, true, $now->format('Y-m-d H:i:s')], [\PDO::PARAM_STR, \PDO::PARAM_INT, \PDO::PARAM_BOOL, \PDO::PARAM_STR]);
        if (1 !== $claimed) {
            return false;
        }
        $this->em->refresh($feed);
        $errors = [];
        $deadline = microtime(true) + 120;
        try {
            $response = $this->http->get($feed->url, FeedParser::MAX_BYTES);
            $items = $this->parser->parse($response['body'], $response['url'], $feed->maxItems);
            unset($response);
            foreach ($items as $item) {
                if (microtime(true) > $deadline) {
                    throw new \RuntimeException('Import time budget reached; remaining items will retry next cycle.');
                }
                $url = $item['url'];
                try {
                    if ($this->hasSeenItem($feed, $url, $item['item_id_hash'])) {
                        continue;
                    }
                    $this->http->validate($url);
                    $entry = $this->entries->findByUrlAndUserId($url, $feed->user->getId());
                    $medium = SpecialGrabbers::mediumUrl($url) && $feed->user->getConfig()?->isMediumGrabberEnabled();
                    $feedHtml = $medium ? ($item['medium_html'] ?? null) : null;
                    if (!$entry && $feedHtml && ($original = MediumExtractor::originalUrl($feedHtml))) {
                        $existing = $this->entries->findByUrlAndUserId($original, $feed->user->getId());
                        if ($existing && !$existing->isNotParsed() && $existing->getContent() && '502' !== (string) $existing->getHttpStatus()) {
                            $entry = $existing;
                        }
                    }
                    if (!$entry) {
                        $entry = new Entry($feed->user);
                        if (XPostExtractor::canonicalUrl($url) || $medium) {
                            $this->content->updateEntry($entry, $url, mediumFeedHtml: $feedHtml);
                            if (502 === $entry->getHttpStatus()) {
                                throw new \RuntimeException('Special public capture unavailable.');
                            }
                        } else {
                            $this->content->updateEntry($entry, $url, $this->extractArticle($url), true);
                        }
                        if ($item['title'] && !XPostExtractor::canonicalUrl($url)) {
                            $entry->setTitle($item['title']);
                        }
                        if ($item['date']) {
                            $this->content->updatePublishedAt($entry, $item['date']);
                        }
                        $this->tags->assignTagsToEntry($entry, array_values(array_unique(array_merge($feed->tags, \array_slice(array_map(static function ($tag) { return mb_substr($tag, 0, 100); }, $item['tags']), 0, 20)))));
                        $this->em->persist($entry);
                        ++$feed->importedCount;
                    }
                    // Entry + seen marker commit together. Failed items remain retryable.
                    $this->em->persist(new RssSeenItem($feed, $url, $item['item_id_hash']));
                    $this->em->flush();
                    // Do not dispatch the legacy image downloader: it has a separate unpinned HTTP path.
                    // Source images remain in sanitized HTML; no server-side media fetch occurs here.
                } catch (\Throwable $e) {
                    $itemHash = substr(hash('sha256', $url), 0, 12);
                    $errors[] = 'Item ' . $itemHash . ': ' . $e->getMessage();
                    $this->reportFailure($feed, $e, $itemHash);
                }
            }
        } catch (\Throwable $e) {
            $errors[] = $e->getMessage();
            $this->reportFailure($feed, $e);
        }
        $feed->lastFetchAt = $now;
        $feed->lastError = $errors ? substr(implode("\n", $errors), 0, 4000) : null;
        $this->em->flush();

        return true;
    }

    public function extractArticle(string $url): array
    {
        $article = $this->http->get($url, FeedParser::MAX_BYTES);
        // A fresh extractor with prefetched content cannot perform secondary or multipage requests.
        $graby = new Graby(['singlepage' => false, 'multipage' => false]);
        $graby->setContentAsPrefetched($this->prepareArticleHtml($article['body']));
        unset($article['body']);
        $extracted = $graby->fetchContent($article['url']);
        if (empty($extracted['html']) || empty($extracted['title']) || $extracted['html'] === $graby->getConfig('error_message')) {
            throw new \RuntimeException('No readable article content.');
        }

        return $extracted;
    }

    private function prepareArticleHtml(string $html): string
    {
        if (\strlen($html) <= PublicHttpClient::DEFAULT_MAX_BYTES || false === stripos($html, '<script')) {
            return $html;
        }

        // Readability copies the whole document while tidying it, before it removes scripts.
        // HTML5 keeps markup inside a script together, including HTML strings in JavaScript.
        $parser = new HTML5(['disable_html_ns' => true]);
        $document = $parser->loadHTML($html);
        $removed = false;
        $scripts = $document->getElementsByTagName('script');
        for ($i = $scripts->length - 1; $i >= 0; --$i) {
            $script = $scripts->item($i);
            if ('application/ld+json' !== strtolower(trim($script->getAttribute('type'))) || \strlen($script->textContent) > PublicHttpClient::DEFAULT_MAX_BYTES) {
                $script->parentNode->removeChild($script);
                $removed = true;
            }
        }

        return $removed ? $parser->saveHTML($document) : $html;
    }

    private function reportFailure(RssFeed $feed, \Throwable $error, ?string $itemHash = null): void
    {
        // The worker handles these exceptions locally so other items and feeds can continue.
        try {
            \Sentry\withScope(static function (Scope $scope) use ($feed, $error, $itemHash): void {
                $scope->setTag('rss.feed_id', (string) $feed->id);
                $scope->setTag('rss.stage', null === $itemHash ? 'feed' : 'item');
                if (null !== $itemHash) {
                    $scope->setExtra('rss.item_hash', $itemHash);
                }
                \Sentry\captureException($error);
            });
        } catch (\Throwable $reportingError) {
            // A telemetry failure must not prevent the worker from recording the original error.
            error_log('Unable to report RSS import failure to Sentry.');
        }
    }

    private function hasSeenItem(RssFeed $feed, string $url, ?string $idHash): bool
    {
        $seen = $this->em->getRepository(RssSeenItem::class);
        $byUrl = $seen->findOneBy(['feed' => $feed, 'urlHash' => hash('sha256', $url)]);
        if (null === $idHash || $byUrl?->itemIdHash === $idHash) {
            return null !== $byUrl;
        }

        if ($seen->findOneBy(['feed' => $feed, 'itemIdHash' => $idHash])) {
            // Remember the new URL in case the publisher drops the ID later.
            if (!$byUrl) {
                $this->em->persist(new RssSeenItem($feed, $url));
                $this->em->flush();
            }

            return true;
        }

        // Older feeds often used the original article URL as their GUID.
        if (!$byUrl && !$seen->findOneBy(['feed' => $feed, 'urlHash' => $idHash])) {
            return false;
        }
        if (!$byUrl) {
            $this->em->persist(new RssSeenItem($feed, $url, $idHash));
        } elseif (null === $byUrl->itemIdHash) {
            $byUrl->itemIdHash = $idHash;
        } else {
            return true;
        }
        $this->em->flush();

        return true;
    }
}
