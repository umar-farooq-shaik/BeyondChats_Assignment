/**
 * LLM Worker - Article Enhancement Pipeline
 * 
 * Flow:
 * 1. Fetch latest article from Laravel API
 * 2. Google search for competitor articles
 * 3. Scrape top 2 competitor articles
 * 4. Use LLM to improve original article
 * 5. Post enhanced article back to Laravel API
 */

require('dotenv').config();
const axios = require('axios');
const cheerio = require('cheerio');
const { OpenAI } = require('openai');

// Configuration
const LARAVEL_API_URL = process.env.LARAVEL_API_URL || 'http://localhost:8000/api';
const OPENAI_API_KEY = process.env.OPENAI_API_KEY;
const SERPAPI_KEY = process.env.SERPAPI_KEY;
const MAX_RETRIES = parseInt(process.env.MAX_RETRIES || '3');
const REQUEST_TIMEOUT = parseInt(process.env.REQUEST_TIMEOUT || '30000');

// Initialize OpenAI client
if (!OPENAI_API_KEY) {
    console.error('ERROR: OPENAI_API_KEY is not set in .env file');
    process.exit(1);
}

const openai = new OpenAI({
    apiKey: OPENAI_API_KEY,
});

/**
 * Fetch the latest (newest, non-generated) article from Laravel API
 */
async function fetchLatestArticle() {
    console.log('📥 Fetching latest article from Laravel API...');
    
    try {
        // Fetch articles sorted by newest first (default API behavior)
        // We need to find the first non-generated article
        const response = await axios.get(`${LARAVEL_API_URL}/articles`, {
            params: {
                per_page: 100, // Get more articles to find a non-generated one
            },
            timeout: REQUEST_TIMEOUT,
        });

        const articles = response.data.data || [];
        
        if (articles.length === 0) {
            throw new Error('No articles found in database');
        }

        // Find the first (newest) article that is NOT already generated
        const article = articles.find(a => !a.is_generated);
        
        if (!article) {
            console.log('⚠️  All articles have been AI-generated. No articles to process.');
            return null;
        }

        console.log(`✓ Found article: "${article.title}" (ID: ${article.id})`);
        return article;
    } catch (error) {
        console.error('❌ Error fetching article:', error.message);
        throw error;
    }
}

/**
 * Search Google for competitor articles
 * Strategy: Use SerpAPI if available, otherwise fallback to basic search
 */
async function searchCompetitorArticles(articleTitle) {
    console.log(`🔍 Searching Google for: "${articleTitle}"`);
    
    const query = `"${articleTitle}" blog OR article`;
    
    // Try SerpAPI first if key is available
    if (SERPAPI_KEY) {
        return await searchWithSerpAPI(query);
    }
    
    // Fallback: Direct Google search (may be rate-limited)
    return await searchWithGoogleDirect(query);
}

/**
 * Search using SerpAPI (more reliable, requires API key)
 */
async function searchWithSerpAPI(query) {
    try {
        const response = await axios.get('https://serpapi.com/search', {
            params: {
                engine: 'google',
                q: query,
                api_key: SERPAPI_KEY,
                num: 10, // Get more results to filter
            },
            timeout: REQUEST_TIMEOUT,
        });

        const results = response.data.organic_results || [];
        
        // Filter out BeyondChats domain and non-blog/article content
        const filtered = results
            .filter(result => {
                const url = result.link || '';
                return (
                    !url.includes('beyondchats.com') &&
                    (url.includes('/blog') || url.includes('/article') || url.includes('/post'))
                );
            })
            .slice(0, 2); // Take top 2

        console.log(`✓ Found ${filtered.length} competitor articles via SerpAPI`);
        return filtered.map(r => ({
            title: r.title,
            url: r.link,
            snippet: r.snippet || '',
        }));
    } catch (error) {
        console.warn('⚠️  SerpAPI search failed:', error.message);
        throw error;
    }
}

/**
 * Fallback: Direct Google search (less reliable, may be blocked)
 * Note: This is a simplified approach. In production, consider using
 * Puppeteer with proper headers or a dedicated scraping service.
 */
async function searchWithGoogleDirect(query) {
    console.warn('⚠️  Using direct Google search (may be rate-limited)');
    
    try {
        // This is a basic implementation
        // In production, you'd want to use Puppeteer or a scraping service
        const searchUrl = `https://www.google.com/search?q=${encodeURIComponent(query)}&num=10`;
        
        const response = await axios.get(searchUrl, {
            headers: {
                'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            },
            timeout: REQUEST_TIMEOUT,
        });

        const $ = cheerio.load(response.data);
        const results = [];

        // Parse Google search results (this may break if Google changes structure)
        $('div.g').each((i, elem) => {
            if (results.length >= 2) return false;

            const $elem = $(elem);
            const link = $elem.find('a').attr('href');
            const title = $elem.find('h3').text();
            const snippet = $elem.find('.VwiC3b').text();

            if (link && title && !link.includes('beyondchats.com')) {
                if (link.includes('/blog') || link.includes('/article') || link.includes('/post')) {
                    results.push({
                        title: title.trim(),
                        url: link,
                        snippet: snippet.trim(),
                    });
                }
            }
        });

        console.log(`✓ Found ${results.length} competitor articles via direct search`);
        return results;
    } catch (error) {
        console.error('❌ Direct Google search failed:', error.message);
        // Return empty array to continue with original article only
        return [];
    }
}

/**
 * Scrape article content from URL
 * Extracts main content, removing headers, footers, ads
 */
async function scrapeArticle(url) {
    console.log(`📄 Scraping: ${url}`);
    
    try {
        const response = await axios.get(url, {
            headers: {
                'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            },
            timeout: REQUEST_TIMEOUT,
        });

        const $ = cheerio.load(response.data);

        // Remove unwanted elements
        $('script, style, nav, header, footer, aside, .ad, .advertisement, .sidebar, .social-share').remove();

        // Try to find main content
        const selectors = [
            'article',
            '.article-content',
            '.post-content',
            '.entry-content',
            '[class*="content"]',
            'main',
        ];

        let content = '';
        for (const selector of selectors) {
            const $content = $(selector).first();
            if ($content.length > 0) {
                content = $content.html();
                if (content && cheerio.load(content).text().length > 200) {
                    break;
                }
            }
        }

        // Fallback to body if no content found
        if (!content || cheerio.load(content).text().length < 200) {
            content = $('body').html();
        }

        // Extract title
        const title = $('h1').first().text() || 
                     $('.article-title, .post-title, [class*="title"]').first().text() ||
                     $('title').text();

        // Clean content: convert to text, remove excessive whitespace
        const textContent = cheerio.load(content).text()
            .replace(/\s+/g, ' ')
            .trim();

        return {
            title: title.trim(),
            content: textContent,
            url: url,
        };
    } catch (error) {
        console.error(`❌ Error scraping ${url}:`, error.message);
        return null;
    }
}

/**
 * Use LLM to improve article based on competitor research
 */
async function improveArticleWithLLM(originalArticle, competitorArticles) {
    console.log('🤖 Improving article with LLM...');

    // Build context from competitors
    let competitorContext = '';
    if (competitorArticles.length > 0) {
        competitorContext = '\n\n## Competitor Articles for Reference:\n\n';
        competitorArticles.forEach((comp, idx) => {
            competitorContext += `### Competitor ${idx + 1}: ${comp.title}\n\n`;
            competitorContext += `${comp.content.substring(0, 2000)}...\n\n`; // Limit to avoid token limits
            competitorContext += `Source: ${comp.url}\n\n---\n\n`;
        });
    }

    const prompt = `You are an expert content writer tasked with improving a blog article while maintaining its original intent and factual accuracy.

## Original Article

**Title:** ${originalArticle.title}

**Content:**
${originalArticle.content}

${competitorContext}

## Your Task

Improve the original article by:

1. **Enhancing clarity and readability** - Make the content more engaging and easier to understand
2. **Matching structure and tone** - Learn from the competitor articles' structure, but maintain the original article's unique voice
3. **Preserving factual meaning** - Do NOT change facts, statistics, or core information
4. **Original wording** - Rewrite in your own words. Do NOT plagiarize or copy-paste from competitors
5. **Better formatting** - Use proper headings, bullet points, and paragraphs for better readability
6. **Cite references** - At the end, add a "References" section listing:
   - Original source: ${originalArticle.source_url || 'N/A'}
   - Competitor sources: ${competitorArticles.map(c => c.url).join(', ') || 'None'}

## Output Format

Return the improved article in Markdown format. Include:
- The improved title
- The improved content with proper formatting
- A "References" section at the end

Do NOT include any meta-commentary or explanations outside the article content itself.`;

    try {
        const completion = await openai.chat.completions.create({
            model: 'gpt-4', // Use gpt-3.5-turbo for cost savings if needed
            messages: [
                {
                    role: 'system',
                    content: 'You are an expert content writer who improves articles while maintaining originality and factual accuracy.',
                },
                {
                    role: 'user',
                    content: prompt,
                },
            ],
            temperature: 0.7,
            max_tokens: 4000,
        });

        const improvedContent = completion.choices[0].message.content;
        console.log('✓ LLM improvement completed');
        
        return improvedContent;
    } catch (error) {
        console.error('❌ LLM error:', error.message);
        throw error;
    }
}

/**
 * Convert Markdown to HTML (basic conversion for common markdown features)
 * This ensures the frontend can display markdown content properly
 */
function markdownToHtml(markdown) {
    if (!markdown) return '';
    
    let html = markdown;
    
    // Process line by line to handle structure properly
    const lines = html.split('\n');
    const processedLines = [];
    let inList = false;
    let listType = null; // 'ul' or 'ol'
    
    for (let i = 0; i < lines.length; i++) {
        const line = lines[i];
        const trimmed = line.trim();
        
        if (!trimmed) {
            if (inList) {
                processedLines.push(`</${listType}>`);
                inList = false;
                listType = null;
            }
            processedLines.push('');
            continue;
        }
        
        // Headers (must be at start of line)
        if (trimmed.startsWith('### ')) {
            if (inList) {
                processedLines.push(`</${listType}>`);
                inList = false;
                listType = null;
            }
            processedLines.push(`<h3>${trimmed.substring(4)}</h3>`);
            continue;
        }
        if (trimmed.startsWith('## ')) {
            if (inList) {
                processedLines.push(`</${listType}>`);
                inList = false;
                listType = null;
            }
            processedLines.push(`<h2>${trimmed.substring(3)}</h2>`);
            continue;
        }
        if (trimmed.startsWith('# ')) {
            if (inList) {
                processedLines.push(`</${listType}>`);
                inList = false;
                listType = null;
            }
            processedLines.push(`<h1>${trimmed.substring(2)}</h1>`);
            continue;
        }
        
        // Lists
        if (trimmed.startsWith('- ') || trimmed.startsWith('* ')) {
            if (!inList || listType !== 'ul') {
                if (inList && listType === 'ol') {
                    processedLines.push('</ol>');
                }
                processedLines.push('<ul>');
                inList = true;
                listType = 'ul';
            }
            let content = trimmed.substring(2);
            content = processInlineMarkdown(content);
            processedLines.push(`<li>${content}</li>`);
            continue;
        }
        
        if (/^\d+\.\s/.test(trimmed)) {
            if (!inList || listType !== 'ol') {
                if (inList && listType === 'ul') {
                    processedLines.push('</ul>');
                }
                processedLines.push('<ol>');
                inList = true;
                listType = 'ol';
            }
            let content = trimmed.replace(/^\d+\.\s/, '');
            content = processInlineMarkdown(content);
            processedLines.push(`<li>${content}</li>`);
            continue;
        }
        
        // Regular paragraph
        if (inList) {
            processedLines.push(`</${listType}>`);
            inList = false;
            listType = null;
        }
        
        let content = processInlineMarkdown(trimmed);
        processedLines.push(`<p>${content}</p>`);
    }
    
    // Close any open list
    if (inList) {
        processedLines.push(`</${listType}>`);
    }
    
    return processedLines.join('\n');
}

/**
 * Process inline markdown (bold, italic, links)
 */
function processInlineMarkdown(text) {
    // Links [text](url) - must be before bold/italic
    text = text.replace(/\[([^\]]+)\]\(([^)]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>');
    
    // Bold **text** or __text__
    text = text.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
    text = text.replace(/__([^_]+)__/g, '<strong>$1</strong>');
    
    // Italic *text* or _text_ (but not if part of bold)
    text = text.replace(/(?<!\*)\*([^*]+)\*(?!\*)/g, '<em>$1</em>');
    text = text.replace(/(?<!_)_([^_]+)_(?!_)/g, '<em>$1</em>');
    
    return text;
}

/**
 * Post improved article back to Laravel API
 */
async function publishImprovedArticle(originalArticle, improvedContent, competitorArticles) {
    console.log('📤 Publishing improved article...');

    // Extract title from improved content (first line or first heading)
    const lines = improvedContent.split('\n');
    let improvedTitle = originalArticle.title;
    
    // Try to find title in markdown
    for (const line of lines) {
        if (line.startsWith('# ')) {
            improvedTitle = line.replace(/^#\s+/, '').trim();
            break;
        }
    }

    // Prepare references array for database
    const competitorUrls = competitorArticles.map(c => c.url);
    const references = [
        {
            type: 'original',
            url: originalArticle.source_url || null,
            title: originalArticle.title,
        },
        ...competitorArticles.map(comp => ({
            type: 'competitor',
            url: comp.url,
            title: comp.title,
        })),
    ];

    // CRITICAL: Ensure references are ALWAYS cited at the bottom of the article
    // Check if references section already exists in the content
    const hasReferencesSection = /##?\s*References?/i.test(improvedContent) || 
                                 /##?\s*Sources?/i.test(improvedContent) ||
                                 /##?\s*Citations?/i.test(improvedContent);
    
    if (!hasReferencesSection && competitorArticles.length > 0) {
        // Append references section to the content
        improvedContent += '\n\n## References\n\n';
        
        // Add original source
        if (originalArticle.source_url) {
            improvedContent += `- **Original Source:** [${originalArticle.title}](${originalArticle.source_url})\n`;
        }
        
        // Add competitor sources
        competitorArticles.forEach((comp, idx) => {
            improvedContent += `- **Reference ${idx + 1}:** [${comp.title}](${comp.url})\n`;
        });
        
        console.log('✓ References section appended to article content');
    }

    // Convert Markdown to HTML for consistent display in frontend
    const htmlContent = markdownToHtml(improvedContent);
    console.log('✓ Converted Markdown to HTML');

    try {
        const response = await axios.put(
            `${LARAVEL_API_URL}/articles/${originalArticle.id}`,
            {
                title: improvedTitle,
                content: htmlContent, // Use HTML content instead of markdown
                is_generated: true,
                references: references,
            },
            {
                timeout: REQUEST_TIMEOUT,
            }
        );

        console.log('✓ Article published successfully');
        return response.data;
    } catch (error) {
        console.error('❌ Error publishing article:', error.message);
        if (error.response) {
            console.error('Response:', error.response.data);
        }
        throw error;
    }
}

/**
 * Main worker function
 */
async function main() {
    console.log('🚀 Starting LLM Worker...\n');

    try {
        // Step 1: Fetch latest article
        const article = await fetchLatestArticle();
        if (!article) {
            console.log('No article to process. Exiting.');
            return;
        }

        // Step 2: Search for competitor articles
        const searchResults = await searchCompetitorArticles(article.title);
        
        // Step 3: Scrape competitor articles
        const competitorArticles = [];
        for (const result of searchResults.slice(0, 2)) {
            const scraped = await scrapeArticle(result.url);
            if (scraped && scraped.content.length > 200) {
                competitorArticles.push(scraped);
            }
        }

        console.log(`✓ Scraped ${competitorArticles.length} competitor articles\n`);

        // Step 4: Improve article with LLM
        const improvedContent = await improveArticleWithLLM(article, competitorArticles);

        // Step 5: Publish improved article
        await publishImprovedArticle(article, improvedContent, competitorArticles);

        console.log('\n✅ Worker completed successfully!');
    } catch (error) {
        console.error('\n❌ Worker failed:', error.message);
        process.exit(1);
    }
}

// Run if called directly
if (require.main === module) {
    main();
}

module.exports = {
    fetchLatestArticle,
    searchCompetitorArticles,
    scrapeArticle,
    improveArticleWithLLM,
    publishImprovedArticle,
    main,
};

