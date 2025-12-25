<?php

namespace App\Console\Commands;

use App\Models\Article;
use Illuminate\Console\Command;

class CleanupArticles extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'articles:cleanup {--force : Force deletion without confirmation}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Clean up unwanted articles from the database';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Starting article cleanup...');

        // Count total articles
        $totalArticles = Article::count();
        $this->info("Total articles in database: {$totalArticles}");

        if ($totalArticles === 0) {
            $this->info('No articles to clean up.');
            return Command::SUCCESS;
        }

        // Option 1: Delete all articles (fresh start)
        if ($this->option('force') || $this->confirm('Do you want to delete ALL articles?', false)) {
            $deleted = Article::query()->delete();
            $this->info("✓ Deleted {$deleted} articles.");
            $this->info('Database is now clean. You can re-run the scraper to get fresh articles.');
            return Command::SUCCESS;
        }

        // Option 2: Delete articles with very short content (likely excerpts)
        $shortContentArticles = Article::whereRaw('LENGTH(content) < 500')->get();
        
        if ($shortContentArticles->count() > 0) {
            $this->warn("Found {$shortContentArticles->count()} articles with content shorter than 500 characters (likely excerpts).");
            
            if ($this->confirm('Delete articles with short content?', true)) {
                $deleted = Article::whereRaw('LENGTH(content) < 500')->delete();
                $this->info("✓ Deleted {$deleted} articles with short content.");
            }
        }

        // Option 3: Delete articles without proper source URLs
        $invalidUrlArticles = Article::where(function ($query) {
            $query->whereNull('source_url')
                  ->orWhere('source_url', '')
                  ->orWhere('source_url', 'not like', '%beyondchats.com%');
        })->get();

        if ($invalidUrlArticles->count() > 0) {
            $this->warn("Found {$invalidUrlArticles->count()} articles with invalid or missing source URLs.");
            
            if ($this->confirm('Delete articles with invalid source URLs?', true)) {
                $deleted = Article::where(function ($query) {
                    $query->whereNull('source_url')
                          ->orWhere('source_url', '')
                          ->orWhere('source_url', 'not like', '%beyondchats.com%');
                })->delete();
                $this->info("✓ Deleted {$deleted} articles with invalid source URLs.");
            }
        }

        // Option 4: Delete duplicate articles (same source_url)
        $duplicates = Article::select('source_url')
            ->groupBy('source_url')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->count() > 0) {
            $this->warn("Found duplicate articles (same source_url).");
            
            if ($this->confirm('Delete duplicate articles (keeping the oldest)?', true)) {
                $duplicateUrls = $duplicates->pluck('source_url')->toArray();
                
                foreach ($duplicateUrls as $url) {
                    $articles = Article::where('source_url', $url)->orderBy('created_at')->get();
                    // Keep the first (oldest), delete the rest
                    if ($articles->count() > 1) {
                        $toDelete = $articles->slice(1);
                        foreach ($toDelete as $article) {
                            $article->delete();
                        }
                    }
                }
                $this->info("✓ Cleaned up duplicate articles.");
            }
        }

        $remaining = Article::count();
        $this->info("\n✓ Cleanup complete. Remaining articles: {$remaining}");

        return Command::SUCCESS;
    }
}

