# BeyondChats Article Enhancement System

A full-stack system for scraping, storing, and automatically enhancing blog articles using LLM-powered content improvement based on competitor research.

## 📋 Table of Contents

- [Project Overview](#project-overview)
- [Architecture](#architecture)
- [System Design](#system-design)
- [Local Setup](#local-setup)
- [Data Flow](#data-flow)
- [Trade-offs & Assumptions](#trade-offs--assumptions)
- [API Documentation](#api-documentation)
- [Usage](#usage)

---

## 🎯 Project Overview

This system automates the process of:
1. **Scraping** the 5 oldest blog articles from `beyondchats.com/blogs`
2. **Storing** them in a database with full CRUD API access
3. **Enhancing** articles using LLM (GPT-4) by researching competitor content
4. **Displaying** both original and AI-enhanced articles in a clean React UI

### Why This Exists

This demonstrates a complete pipeline for content enhancement that:
- Maintains original intent and factual accuracy
- Learns from top-ranking competitor articles
- Produces original, non-plagiarized improvements
- Provides a production-ready API and UI

---

## 🏗️ Architecture

### High-Level Architecture

```
┌─────────────┐
│   React     │  Frontend (Port 5173)
│  Frontend   │
└──────┬──────┘
       │ HTTP
       ▼
┌─────────────┐
│   Laravel   │  Backend API (Port 8000)
│   Backend   │
└──────┬──────┘
       │
       ├──► SQLite Database
       │
       └──► API Endpoints
              │
              ▼
       ┌─────────────┐
       │ NodeJS      │  LLM Worker
       │ LLM Worker  │
       └──────┬──────┘
              │
              ├──► Google Search API
              ├──► Web Scraping
              └──► OpenAI API
```

### Component Breakdown

#### 1. **Laravel Backend** (`/backend`)
- **Purpose**: API server, database, and scraper
- **Tech**: Laravel 10+, SQLite/MySQL
- **Key Features**:
  - RESTful CRUD API for articles
  - Artisan command for scraping
  - Idempotent scraping (no duplicates)

#### 2. **NodeJS LLM Worker** (`/llm-worker`)
- **Purpose**: Automated article enhancement
- **Tech**: Node.js 18+, OpenAI API, Cheerio
- **Key Features**:
  - Fetches latest article from Laravel API
  - Searches Google for competitor articles
  - Scrapes and analyzes competitor content
  - Uses LLM to improve original article
  - Posts enhanced article back to API

#### 3. **React Frontend** (`/frontend`)
- **Purpose**: User interface for viewing articles
- **Tech**: React 19, Vite, React Router
- **Key Features**:
  - Article listing with pagination
  - Article detail view
  - Badge indicators (Original vs AI-Updated)
  - Responsive design

---

## 🧠 System Design

### Phase 1: Laravel Backend

#### Scraper Strategy

**Finding Oldest Articles:**
- **Approach**: Navigate to the last page of pagination (oldest articles are typically at the end)
- **Method**: Parse pagination links to find the maximum page number
- **Fallback**: If no pagination found, assume single page and take first 5 articles

**Scraping Method:**
- **Choice**: Laravel HTTP Client + Symfony DOMCrawler
- **Rationale**: 
  - Built into Laravel (no extra dependencies)
  - Reliable for static HTML
  - Good performance for small-scale scraping

**Idempotency:**
- Uses `source_url` as unique constraint
- Prevents duplicate articles on re-runs

#### Database Schema

```sql
articles
├── id (primary key)
├── title (string)
├── slug (string, unique)
├── content (text)
├── source_url (string, unique)
├── is_generated (boolean, default: false)
├── references (json, nullable)
├── created_at
└── updated_at
```

### Phase 2: NodeJS LLM Worker

#### Architecture Decisions

**Why NodeJS instead of Laravel Jobs?**
- **Better HTTP handling**: Node's async nature excels at multiple concurrent HTTP requests
- **LLM API integration**: Simpler with Node's ecosystem (OpenAI SDK)
- **Scraping libraries**: Cheerio/JSDOM are more mature in Node
- **Separation of concerns**: Keeps LLM logic separate from main API

**Google Search Approach:**
- **Primary**: SerpAPI (if API key provided) - most reliable
- **Fallback**: Direct Google scraping (may be rate-limited)
- **Trade-off**: SerpAPI costs money but is reliable; direct scraping is free but fragile

**Why 2 Competitor Articles?**
- **Balance**: Enough context for quality improvement without excessive token costs
- **Prompt size**: 2 articles + original keeps prompt under 8K tokens (GPT-4 limit)
- **Quality**: More than 2 can dilute focus; 2 provides good diversity

**LLM Prompt Engineering:**
- **Explicit instructions** for originality (no plagiarism)
- **Factual preservation** requirements
- **Reference citation** at the end
- **Structured output** (Markdown format)

### Phase 3: React Frontend

**Design Philosophy:**
- **Simplicity**: No state management libraries (React hooks sufficient)
- **Clarity**: Clear visual distinction between original and AI-enhanced articles
- **Responsiveness**: Mobile-first design
- **Performance**: Minimal dependencies

---

## 🚀 Local Setup

### Prerequisites

- PHP 8.1+ with extensions: `pdo_sqlite`, `curl`, `dom`, `xml`
- Composer
- Node.js 18+
- npm or yarn
- OpenAI API key (for LLM worker)

### Backend Setup

```bash
cd backend

# Install dependencies
composer install

# Configure environment
cp .env.example .env
php artisan key:generate

# Configure database (SQLite)
# Edit .env:
# DB_CONNECTION=sqlite
# DB_DATABASE=/absolute/path/to/backend/database/database.sqlite

# Create database file
touch database/database.sqlite

# Run migrations
php artisan migrate

# Start server
php artisan serve
# API available at http://localhost:8000/api
```

**Note**: If SQLite driver is missing, install it:
```bash
# Ubuntu/Debian
sudo apt-get install php-sqlite3

# Or use MySQL (update .env accordingly)
```

### Scraper Command

```bash
cd backend
php artisan scrape:beyondchats-blogs
```

This will:
1. Find the last page of blog listings
2. Extract article links
3. Scrape full content for 5 oldest articles
4. Store in database (skipping duplicates)

### NodeJS Worker Setup

```bash
cd llm-worker

# Install dependencies
npm install

# Configure environment
cp .env.example .env
# Edit .env and add:
# - LARAVEL_API_URL=http://localhost:8000/api
# - OPENAI_API_KEY=your_key_here
# - SERPAPI_KEY=your_key_here (optional)

# Run worker
npm start
```

**Worker Flow:**
1. Fetches latest article from Laravel API
2. Searches Google for competitor articles
3. Scrapes top 2 competitor articles
4. Sends to OpenAI for improvement
5. Posts enhanced article back to API

### Frontend Setup

```bash
cd frontend

# Install dependencies
npm install

# Configure API URL (optional)
# Create .env.local:
# VITE_API_BASE_URL=http://localhost:8000/api

# Start dev server
npm run dev
# Available at http://localhost:5173
```

---

## 🔄 Data Flow

### Scraping Flow

```
User runs: php artisan scrape:beyondchats-blogs
    │
    ├─► Fetch https://beyondchats.com/blogs/
    ├─► Parse pagination → Find last page
    ├─► Extract article links from last page
    ├─► For each of 5 oldest articles:
    │   ├─► Fetch article page
    │   ├─► Extract title, content
    │   ├─► Check if exists (source_url)
    │   └─► Store in database
    └─► Done
```

### Enhancement Flow

```
NodeJS Worker starts
    │
    ├─► GET /api/articles (latest)
    ├─► Skip if is_generated = true
    │
    ├─► Google Search: "<title>" blog OR article
    ├─► Filter: Exclude beyondchats.com, only blog/article URLs
    ├─► Take top 2 results
    │
    ├─► For each competitor:
    │   ├─► Scrape article content
    │   └─► Extract title, main content
    │
    ├─► Build LLM prompt:
    │   ├─► Original article
    │   ├─► 2 competitor articles
    │   └─► Improvement instructions
    │
    ├─► Call OpenAI API (GPT-4)
    ├─► Receive improved content (Markdown)
    │
    └─► PUT /api/articles/{id}
        ├─► Update content
        ├─► Set is_generated = true
        └─► Store references (original + competitors)
```

### Display Flow

```
User visits: http://localhost:5173/articles
    │
    ├─► React fetches: GET /api/articles
    ├─► Display article cards
    │   ├─► Title
    │   ├─► Preview (first 200 chars)
    │   ├─► Badge (Original / AI-Updated)
    │   └─► Link to detail
    │
    └─► User clicks article
        ├─► Navigate to /articles/:id
        ├─► Fetch: GET /api/articles/:id
        └─► Display full content + references
```

---

## ⚖️ Trade-offs & Assumptions

### Assumptions Made

1. **Static HTML**: Assumes `beyondchats.com/blogs` serves static HTML (not JS-rendered)
   - **If JS-rendered**: Would need Puppeteer/Playwright

2. **Pagination Pattern**: Assumes standard pagination links
   - **Fallback**: Takes first 5 articles if pagination not found

3. **Article Structure**: Assumes common blog post HTML patterns
   - **Selectors**: Tries multiple common selectors (article, .content, etc.)

4. **Small Dataset**: Optimized for < 100 articles
   - **Scaling**: Would need caching, queue system for larger scale

5. **No Authentication**: APIs are open (no auth middleware)
   - **Production**: Should add API keys or OAuth

### Shortcuts Taken

1. **SQLite Driver**: May not be installed (documented in setup)
   - **Alternative**: Use MySQL (change .env)

2. **Google Scraping**: Direct scraping may be rate-limited
   - **Better**: Use SerpAPI or Google Custom Search API

3. **Error Handling**: Basic error handling (logs errors, continues)
   - **Production**: Should have retry logic, dead-letter queue

4. **Content Cleaning**: Basic HTML cleaning
   - **Better**: Use libraries like `readability` or `mercury-parser`

5. **LLM Model**: Uses GPT-4 (expensive)
   - **Alternative**: GPT-3.5-turbo for cost savings

### What Was Intentionally Skipped

1. **Authentication/Authorization**: No user auth system
2. **Rate Limiting**: No API rate limiting
3. **Caching**: No Redis/cache layer
4. **Queue System**: Worker runs manually (not scheduled)
5. **Testing**: No unit/integration tests
6. **Docker**: No containerization
7. **CI/CD**: No deployment pipeline
8. **Monitoring**: No logging/monitoring system

### What I'd Improve With More Time

1. **Robust Scraping**:
   - Use Puppeteer for JS-rendered sites
   - Implement retry logic with exponential backoff
   - Add content extraction library (readability)

2. **Queue System**:
   - Laravel queues for async processing
   - Scheduled jobs for automatic enhancement
   - Failed job handling

3. **Better Google Search**:
   - Integrate Google Custom Search API
   - Cache search results
   - Better filtering logic

4. **LLM Optimization**:
   - Token usage optimization
   - Streaming responses
   - Cost tracking
   - A/B testing different prompts

5. **Frontend Enhancements**:
   - Search/filter functionality
   - Comparison view (original vs enhanced)
   - Loading states, error boundaries

6. **Production Readiness**:
   - Docker Compose setup
   - Environment-based configuration
   - Logging (Laravel Log, Winston)
   - Monitoring (Sentry, DataDog)

---

## 📡 API Documentation

### Base URL
```
http://localhost:8000/api
```

### Endpoints

#### GET /articles
List all articles with pagination.

**Query Parameters:**
- `per_page` (optional, default: 15, max: 100)

**Response:**
```json
{
  "data": [
    {
      "id": 1,
      "title": "Article Title",
      "slug": "article-title",
      "content": "<p>Article content...</p>",
      "source_url": "https://beyondchats.com/blog/...",
      "is_generated": false,
      "references": null,
      "created_at": "2025-12-25T10:00:00.000000Z",
      "updated_at": "2025-12-25T10:00:00.000000Z"
    }
  ],
  "meta": {
    "current_page": 1,
    "last_page": 5,
    "per_page": 15,
    "total": 75
  }
}
```

#### GET /articles/{id}
Get a single article by ID.

**Response:**
```json
{
  "data": {
    "id": 1,
    "title": "Article Title",
    "slug": "article-title",
    "content": "<p>Article content...</p>",
    "source_url": "https://beyondchats.com/blog/...",
    "is_generated": true,
    "references": [
      {
        "type": "original",
        "url": "https://beyondchats.com/blog/...",
        "title": "Original Title"
      },
      {
        "type": "competitor",
        "url": "https://competitor.com/article"
      }
    ],
    "created_at": "2025-12-25T10:00:00.000000Z",
    "updated_at": "2025-12-25T11:00:00.000000Z"
  }
}
```

#### POST /articles
Create a new article.

**Request Body:**
```json
{
  "title": "New Article",
  "content": "<p>Article content...</p>",
  "source_url": "https://example.com/article",
  "is_generated": false,
  "references": null
}
```

**Response:** 201 Created with article data

#### PUT /articles/{id}
Update an existing article.

**Request Body:**
```json
{
  "title": "Updated Title",
  "content": "<p>Updated content...</p>",
  "is_generated": true,
  "references": [...]
}
```

**Response:** 200 OK with updated article data

#### DELETE /articles/{id}
Delete an article.

**Response:** 200 OK with success message

---

## 💻 Usage

### Scraping Articles

```bash
cd backend
php artisan scrape:beyondchats-blogs
```

### Running the LLM Worker

```bash
cd llm-worker
npm start
```

The worker will:
1. Find the latest non-generated article
2. Enhance it using LLM
3. Update it in the database

### Viewing Articles

1. Start Laravel backend: `php artisan serve`
2. Start React frontend: `npm run dev` (in frontend/)
3. Visit: `http://localhost:5173/articles`

---

## 🔧 Configuration

### Environment Variables

#### Backend (.env)
```env
DB_CONNECTION=sqlite
DB_DATABASE=/absolute/path/to/database.sqlite
APP_URL=http://localhost:8000
```

#### LLM Worker (.env)
```env
LARAVEL_API_URL=http://localhost:8000/api
OPENAI_API_KEY=sk-...
SERPAPI_KEY=... (optional)
```

#### Frontend (.env.local)
```env
VITE_API_BASE_URL=http://localhost:8000/api
```

---

## 📝 Notes

- **SQLite Driver**: Ensure PHP SQLite extension is installed
- **CORS**: Laravel CORS is configured for local development
- **Rate Limits**: Google scraping may be rate-limited; use SerpAPI for production
- **LLM Costs**: GPT-4 is expensive; consider GPT-3.5-turbo for cost savings
- **Scraping Ethics**: Respect robots.txt and rate limits

---

## 🚧 Known Limitations

1. Scraper assumes static HTML (may fail on JS-rendered sites)
2. Google search fallback is fragile (use SerpAPI for reliability)
3. No authentication (APIs are open)
4. No queue system (worker runs manually)
5. Basic error handling (needs improvement for production)

---

## 📄 License

This is a technical assignment project for BeyondChats.

---

## 👤 Author:
Umar Farooq


