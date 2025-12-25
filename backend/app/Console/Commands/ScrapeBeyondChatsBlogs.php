<?php

namespace App\Console\Commands;

use App\Models\Article;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\DomCrawler\Crawler;

class ScrapeBeyondChatsBlogs extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'scrape:beyondchats-blogs';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Scrape the 5 oldest blog articles from beyondchats.com/blogs';

    private const BASE_URL = 'https://beyondchats.com/blogs/';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Starting scrape of BeyondChats blogs...');

        try {
            // Strategy: Find the last page (oldest articles) by checking pagination
            $lastPage = $this->findLastPage();
            $this->info("Found last page: {$lastPage}");

            // Fetch articles from the last page
            $articles = $this->fetchArticlesFromPage($lastPage);
            $this->info("Found " . count($articles) . " articles on last page");

            if (count($articles) === 0) {
                $this->error("No articles found on the last page.");
                return Command::FAILURE;
            }

            // Take the LAST 5 articles from the last page (oldest articles)
            // Most blogs show newest first, so on the last page, the oldest are at the end
            // If there are fewer than 5, take all available
            $oldestArticles = array_slice($articles, -5);
            
            if (count($oldestArticles) < 5) {
                $this->warn("Only found " . count($oldestArticles) . " articles on the last page (requested 5 oldest).");
            }

            // Filter out invalid articles before attempting to scrape
            $validArticles = [];
            foreach ($oldestArticles as $articleData) {
                $url = $articleData['url'] ?? '';
                
                // Pre-validate URLs to skip invalid ones
                if (empty($url)) {
                    continue;
                }
                
                // Skip protocol links
                if (preg_match('/^[a-z]+:/i', $url) && !preg_match('/^https?:\/\//i', $url)) {
                    $this->warn("Skipping invalid protocol link: {$url}");
                    continue;
                }
                
                // Skip share links with template variables
                if (str_contains($url, '%prefix%') || str_contains($url, '%text%') || 
                    str_contains($url, '%url%') || str_contains($url, '%suffix%')) {
                    $this->warn("Skipping share link: {$url}");
                    continue;
                }
                
                // Ensure it's a valid HTTP/HTTPS URL
                if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('/^https?:\/\//i', $url)) {
                    $this->warn("Skipping invalid URL: {$url}");
                    continue;
                }
                
                $validArticles[] = $articleData;
            }

            if (count($validArticles) < 5 && count($articles) > count($oldestArticles)) {
                $this->info("Found " . count($validArticles) . " valid articles, trying to get more from the last page...");
                // Try to get more articles from the end of the list
                $additionalArticles = array_slice($articles, -10);
                foreach ($additionalArticles as $articleData) {
                    if (count($validArticles) >= 5) break;
                    
                    $url = $articleData['url'] ?? '';
                    if (empty($url)) continue;
                    
                    // Skip if already in valid articles
                    if (in_array($url, array_column($validArticles, 'url'))) {
                        continue;
                    }
                    
                    // Validate URL
                    if (preg_match('/^[a-z]+:/i', $url) && !preg_match('/^https?:\/\//i', $url)) {
                        continue;
                    }
                    if (str_contains($url, '%prefix%') || str_contains($url, '%text%') || 
                        str_contains($url, '%url%') || str_contains($url, '%suffix%')) {
                        continue;
                    }
                    if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('/^https?:\/\//i', $url)) {
                        continue;
                    }
                    
                    $validArticles[] = $articleData;
                }
            }

            $this->info("Found " . count($validArticles) . " valid articles to scrape (target: 5)");

            $scrapedCount = 0;
            foreach ($validArticles as $articleData) {
                if ($this->scrapeAndStoreArticle($articleData)) {
                    $scrapedCount++;
                    if ($scrapedCount >= 5) {
                        break; // Stop once we've successfully scraped 5 articles
                    }
                }
            }

            $this->info("Successfully scraped {$scrapedCount} articles.");
            return Command::SUCCESS;
        } catch (\Exception $e) {
            $this->error("Error: " . $e->getMessage());
            $this->error($e->getTraceAsString());
            return Command::FAILURE;
        }
    }

    /**
     * Find the last page number by checking pagination
     * Assumption: Pagination exists and we can find the last page link
     */
    private function findLastPage(): int
    {
        $response = Http::timeout(30)->get(self::BASE_URL);

        if (!$response->successful()) {
            throw new \Exception("Failed to fetch blogs page: " . $response->status());
        }

        $crawler = new Crawler($response->body());

        // Try to find pagination - common patterns:
        // 1. Links with page numbers
        // 2. "Last" or "Next" buttons
        // 3. Page number in URL pattern

        // Strategy: Look for pagination links and find the highest number
        $maxPage = 1;
        $crawler->filter('a')->each(function (Crawler $node) use (&$maxPage) {
            $href = $node->attr('href');
            $text = $node->text();

            // Check if it's a pagination link
            if ($href && preg_match('/page[=\/](\d+)/i', $href, $matches)) {
                $pageNum = (int) $matches[1];
                $maxPage = max($maxPage, $pageNum);
            }

            // Also check text for page numbers
            if (preg_match('/^(\d+)$/', trim($text), $matches)) {
                $pageNum = (int) $matches[1];
                if ($pageNum > 1 && $pageNum < 100) { // Reasonable page limit
                    $maxPage = max($maxPage, $pageNum);
                }
            }
        });

        // If no pagination found, assume single page
        return $maxPage;
    }

    /**
     * Fetch article links and metadata from a specific page
     */
    private function fetchArticlesFromPage(int $page): array
    {
        $url = $page > 1 ? self::BASE_URL . "?page={$page}" : self::BASE_URL;
        $response = Http::timeout(30)->get($url);

        if (!$response->successful()) {
            throw new \Exception("Failed to fetch page {$page}: " . $response->status());
        }

        $crawler = new Crawler($response->body());
        $articles = [];

        // Common blog listing patterns:
        // - Article cards with links
        // - Blog post titles as links
        // - Article preview sections

        // Strategy: Find all links that point to blog posts
        // Assumption: Blog post URLs contain '/blog/' or '/blogs/' or similar pattern
        $crawler->filter('a')->each(function (Crawler $node) use (&$articles) {
            $href = $node->attr('href');
            $title = trim($node->text());

            if (!$href || !$title || strlen($title) < 10) {
                return;
            }

            // Skip protocol links (whatsapp://, tel:, mailto:, etc.)
            if (preg_match('/^[a-z]+:/i', $href) && !preg_match('/^https?:\/\//i', $href)) {
                return;
            }

            // Skip share links with template variables
            if (str_contains($href, '%prefix%') || str_contains($href, '%text%') || 
                str_contains($href, '%url%') || str_contains($href, '%suffix%')) {
                return;
            }

            // Convert relative URLs to absolute
            if (str_starts_with($href, '/')) {
                $href = 'https://beyondchats.com' . $href;
            } elseif (!str_starts_with($href, 'http')) {
                $href = self::BASE_URL . ltrim($href, '/');
            }

            // Validate URL is a proper HTTP/HTTPS URL
            if (!filter_var($href, FILTER_VALIDATE_URL) || !preg_match('/^https?:\/\//i', $href)) {
                return;
            }

            // Filter: Only include blog post URLs from beyondchats.com
            // Exclude share buttons, social links, etc.
            if (
                str_contains($href, 'beyondchats.com') &&
                (str_contains($href, '/blog') || str_contains($href, '/article')) &&
                !str_contains($href, '/share') &&
                !str_contains($href, '/social') &&
                !str_contains($href, '?share=') &&
                !str_contains($href, '&share=') &&
                !in_array($href, array_column($articles, 'url'))
            ) {
                $articles[] = [
                    'url' => $href,
                    'title' => $title,
                ];
            }
        });

        // Also try to find article containers directly
        // Common selectors: article, .blog-post, .article-card, etc.
        $selectors = ['article', '.blog-post', '.article-card', '.post', '[class*="article"]', '[class*="blog"]'];
        
        foreach ($selectors as $selector) {
            $crawler->filter($selector)->each(function (Crawler $node) use (&$articles) {
                $link = $node->filter('a')->first();
                if ($link->count() > 0) {
                    $href = $link->attr('href');
                    $title = trim($link->text()) ?: trim($node->filter('h1, h2, h3, .title')->first()->text());

                    if ($href && $title && strlen($title) >= 10) {
                        // Skip protocol links (whatsapp://, tel:, mailto:, etc.)
                        if (preg_match('/^[a-z]+:/i', $href) && !preg_match('/^https?:\/\//i', $href)) {
                            return;
                        }

                        // Skip share links with template variables
                        if (str_contains($href, '%prefix%') || str_contains($href, '%text%') || 
                            str_contains($href, '%url%') || str_contains($href, '%suffix%')) {
                            return;
                        }

                        if (str_starts_with($href, '/')) {
                            $href = 'https://beyondchats.com' . $href;
                        } elseif (!str_starts_with($href, 'http')) {
                            $href = self::BASE_URL . ltrim($href, '/');
                        }

                        // Validate URL is a proper HTTP/HTTPS URL
                        if (!filter_var($href, FILTER_VALIDATE_URL) || !preg_match('/^https?:\/\//i', $href)) {
                            return;
                        }

                        // Filter: Only include blog post URLs from beyondchats.com
                        // Exclude share buttons, social links, etc.
                        if (
                            str_contains($href, 'beyondchats.com') &&
                            (str_contains($href, '/blog') || str_contains($href, '/article')) &&
                            !str_contains($href, '/share') &&
                            !str_contains($href, '/social') &&
                            !str_contains($href, '?share=') &&
                            !str_contains($href, '&share=') &&
                            !in_array($href, array_column($articles, 'url'))
                        ) {
                            $articles[] = [
                                'url' => $href,
                                'title' => $title,
                            ];
                        }
                    }
                }
            });
        }

        return array_values($articles);
    }

    /**
     * Scrape full article content and store in database
     * Idempotent: Won't create duplicates based on source_url
     */
    private function scrapeAndStoreArticle(array $articleData): bool
    {
        $sourceUrl = $articleData['url'];

        // Validate URL before attempting to scrape
        if (!filter_var($sourceUrl, FILTER_VALIDATE_URL) || !preg_match('/^https?:\/\//i', $sourceUrl)) {
            $this->error("Invalid URL format: {$sourceUrl}");
            return false;
        }

        // Skip non-HTTP/HTTPS URLs
        if (!str_starts_with($sourceUrl, 'http://') && !str_starts_with($sourceUrl, 'https://')) {
            $this->error("Skipping non-HTTP URL: {$sourceUrl}");
            return false;
        }

        // Check if article already exists (idempotency)
        if (Article::where('source_url', $sourceUrl)->exists()) {
            $this->warn("Article already exists: {$sourceUrl}");
            return false;
        }

        $this->info("Scraping: {$articleData['title']}");

        try {
            $response = Http::timeout(30)->get($sourceUrl);

            if (!$response->successful()) {
                $this->error("Failed to fetch article: {$sourceUrl}");
                return false;
            }

            $crawler = new Crawler($response->body());

            // Extract title (use provided or scrape)
            $title = $articleData['title'] ?: $this->extractTitle($crawler);

            // Extract main content
            $content = $this->extractContent($crawler);

            if (empty($content)) {
                $this->warn("No content found for: {$sourceUrl}");
                return false;
            }

            // Validate content length - ensure we have full article, not just excerpt
            $textLength = strlen(strip_tags($content));
            if ($textLength < 500) {
                $this->warn("Content too short ({$textLength} chars) for: {$sourceUrl} - likely an excerpt, skipping");
                return false;
            }

            $this->info("  Content length: {$textLength} characters");

            // Create article
            Article::create([
                'title' => $title,
                'slug' => Article::generateSlug($title),
                'content' => $content,
                'source_url' => $sourceUrl,
                'is_generated' => false,
            ]);

            $this->info("✓ Stored: {$title}");
            return true;
        } catch (\Exception $e) {
            $this->error("Error scraping {$sourceUrl}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Extract article title from page
     */
    private function extractTitle(Crawler $crawler): string
    {
        // Try common title selectors
        $selectors = ['h1', '.article-title', '.post-title', '[class*="title"]', 'title'];

        foreach ($selectors as $selector) {
            $node = $crawler->filter($selector)->first();
            if ($node->count() > 0) {
                $title = trim($node->text());
                if (strlen($title) > 10) {
                    return $title;
                }
            }
        }

        return 'Untitled Article';
    }

    /**
     * Extract main article content, removing headers, footers, ads
     * This method ensures we get the FULL article content, not just excerpts
     */
    private function extractContent(Crawler $crawler): string
    {
        // More specific selectors for article content (prioritize these)
        $primarySelectors = [
            'article .article-body',
            'article .post-body',
            'article .entry-body',
            '.article-content .content',
            '.post-content .content',
            '.entry-content .content',
            'article main',
            'main article',
        ];

        // Try primary selectors first (more specific)
        foreach ($primarySelectors as $selector) {
            $node = $crawler->filter($selector)->first();
            if ($node->count() > 0) {
                $textLength = strlen(strip_tags($node->html()));
                if ($textLength > 500) { // Ensure it's substantial content, not just excerpt
                    $content = $this->extractAndCleanContent($node);
                    if (strlen(strip_tags($content)) > 500) {
                        return $content;
                    }
                }
            }
        }

        // Try common content selectors
        $selectors = [
            'article',
            '.article-content',
            '.post-content',
            '.entry-content',
            '.content',
            '[class*="article-content"]',
            '[class*="post-content"]',
            '[class*="entry-content"]',
            'main',
        ];

        foreach ($selectors as $selector) {
            $node = $crawler->filter($selector)->first();
            if ($node->count() > 0) {
                $textLength = strlen(strip_tags($node->html()));
                
                // Skip if content is too short (likely an excerpt or preview)
                if ($textLength < 300) {
                    continue;
                }

                $content = $this->extractAndCleanContent($node);
                $cleanTextLength = strlen(strip_tags($content));
                
                // Only return if we have substantial content
                if ($cleanTextLength > 500) {
                    return $content;
                }
            }
        }

        // Fallback: Try to find the largest content block
        // Use a safer approach - collect nodes first, then process
        try {
            $allContentBlocks = $crawler->filter('div, section, article, main');
            $bestContent = '';
            $bestLength = 0;
            $nodesToCheck = [];

            // First pass: collect nodes to check (avoid DOM manipulation during iteration)
            foreach ($allContentBlocks as $domNode) {
                try {
                    $node = new Crawler($domNode);
                    $class = $node->attr('class') ?? '';
                    $id = $node->attr('id') ?? '';
                    
                    // Skip if it's likely a navigation, header, footer, or sidebar
                    if (stripos($class, 'nav') !== false || 
                        stripos($class, 'header') !== false || 
                        stripos($class, 'footer') !== false ||
                        stripos($class, 'sidebar') !== false ||
                        stripos($class, 'menu') !== false ||
                        stripos($id, 'nav') !== false ||
                        stripos($id, 'header') !== false ||
                        stripos($id, 'footer') !== false) {
                        continue;
                    }

                    $nodesToCheck[] = $node;
                } catch (\Exception $e) {
                    // Skip problematic nodes
                    continue;
                }
            }

            // Second pass: process collected nodes
            foreach ($nodesToCheck as $node) {
                try {
                    $content = $this->extractAndCleanContent($node);
                    $textLength = strlen(strip_tags($content));
                    
                    if ($textLength > $bestLength && $textLength > 500) {
                        $bestLength = $textLength;
                        $bestContent = $content;
                    }
                } catch (\Exception $e) {
                    // Continue to next node if this one fails
                    continue;
                }
            }
        } catch (\Exception $e) {
            // If fallback fails, continue to next strategy
        }

        if (!empty($bestContent)) {
            return $bestContent;
        }

        // Last resort: Get body content but be more aggressive with cleaning
        $body = $crawler->filter('body')->first();
        if ($body->count() > 0) {
            $content = $this->extractAndCleanContent($body);
            $textLength = strlen(strip_tags($content));
            
            if ($textLength > 500) {
                return $content;
            }
        }

        return '';
    }

    /**
     * Extract and clean content from a node
     * Uses a safer approach to avoid DOM manipulation errors
     */
    private function extractAndCleanContent(Crawler $node): string
    {
        try {
            // Get HTML first (safer than DOM manipulation)
            $html = $node->html();
            
            if (empty($html)) {
                return '';
            }

            // Use regex to remove unwanted elements (safer than DOM manipulation)
            // Remove script and style tags completely
            $html = preg_replace('/<script\b[^<]*(?:(?!<\/script>)<[^<]*)*<\/script>/is', '', $html);
            $html = preg_replace('/<style\b[^<]*(?:(?!<\/style>)<[^<]*)*<\/style>/is', '', $html);
            
            // Remove semantic unwanted elements (but be careful with nested content)
            $unwantedElements = ['nav', 'header', 'footer', 'aside'];
            foreach ($unwantedElements as $tag) {
                // Only remove if it's a direct child or top-level element
                $html = preg_replace('/<' . $tag . '\b[^>]*>.*?<\/' . $tag . '>/is', '', $html);
            }

            // Remove elements with unwanted classes (be more specific)
            $unwantedClasses = [
                'ad', 'advertisement', 'sidebar', 'social-share', 
                'share-buttons', 'related-posts', 'comments-section',
                'author-box', 'breadcrumb', 'pagination', 
                'newsletter', 'subscribe-form', 'post-tags', 'post-categories'
            ];
            
            foreach ($unwantedClasses as $class) {
                // Match opening tag with class, then everything until closing tag
                $html = preg_replace('/<[^>]*class="[^"]*\b' . preg_quote($class, '/') . '\b[^"]*"[^>]*>.*?<\/[^>]+>/is', '', $html);
            }

            // Remove elements with unwanted IDs
            $unwantedIds = ['nav', 'navigation', 'menu', 'sidebar', 'header', 'footer'];
            foreach ($unwantedIds as $id) {
                $html = preg_replace('/<[^>]*id="[^"]*\b' . preg_quote($id, '/') . '\b[^"]*"[^>]*>.*?<\/[^>]+>/is', '', $html);
            }

            // Remove self-closing unwanted elements
            $html = preg_replace('/<[^>]*(class|id)="[^"]*\b(ad|advertisement|sidebar|nav|menu)\b[^"]*"[^>]*\/?>/i', '', $html);

            return $this->cleanHtml($html);
        } catch (\Exception $e) {
            // Fallback: just get the HTML and clean it minimally
            try {
                $html = $node->html();
                // Just remove scripts and styles
                $html = preg_replace('/<script\b[^<]*(?:(?!<\/script>)<[^<]*)*<\/script>/is', '', $html);
                $html = preg_replace('/<style\b[^<]*(?:(?!<\/style>)<[^<]*)*<\/style>/is', '', $html);
                return $this->cleanHtml($html);
            } catch (\Exception $e2) {
                // Last resort: get text content only
                try {
                    return strip_tags($node->text());
                } catch (\Exception $e3) {
                    return '';
                }
            }
        }
    }

    /**
     * Clean HTML content while preserving structure
     */
    private function cleanHtml(string $html): string
    {
        if (empty($html)) {
            return '';
        }

        // Remove excessive whitespace between tags
        $html = preg_replace('/>\s+</', '><', $html);
        
        // Clean up multiple spaces (but preserve single spaces)
        $html = preg_replace('/[ \t]+/', ' ', $html);
        
        // Clean up multiple newlines
        $html = preg_replace('/\n{3,}/', "\n\n", $html);
        
        // Remove empty paragraphs
        $html = preg_replace('/<p>\s*<\/p>/i', '', $html);
        
        // Trim
        $html = trim($html);
        
        return $html;
    }
}
