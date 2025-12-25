import { useState, useEffect } from 'react';
import { Link } from 'react-router-dom';
import { articleService } from '../services/api';
import './ArticlesList.css';

function ArticlesList() {
  const [articles, setArticles] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [pagination, setPagination] = useState({
    current_page: 1,
    last_page: 1,
    per_page: 15,
    total: 0,
  });

  useEffect(() => {
    fetchArticles();
  }, []);

  const fetchArticles = async () => {
    try {
      setLoading(true);
      setError(null);
      const data = await articleService.getAll();
      setArticles(data.data || []);
      setPagination(data.meta || {});
    } catch (err) {
      setError(err.message || 'Failed to fetch articles');
      console.error('Error fetching articles:', err);
    } finally {
      setLoading(false);
    }
  };

  if (loading) {
    return (
      <div className="articles-container">
        <div className="loading">Loading articles...</div>
      </div>
    );
  }

  if (error) {
    return (
      <div className="articles-container">
        <div className="error">Error: {error}</div>
      </div>
    );
  }

  return (
    <div className="articles-container">
      <header className="articles-header">
        <h1>Blog Articles</h1>
        <p className="subtitle">Browse our collection of articles</p>
      </header>

      {articles.length === 0 ? (
        <div className="empty-state">
          <p>No articles found.</p>
          <p className="hint">Run the scraper command to fetch articles.</p>
        </div>
      ) : (
        <>
          <div className="articles-grid">
            {articles.map((article) => (
              <article key={article.id} className="article-card">
                <div className="article-header">
                  <h2 className="article-title">
                    <Link to={`/articles/${article.id}`}>{article.title}</Link>
                  </h2>
                  <span
                    className={`badge ${article.is_generated ? 'badge-ai' : 'badge-original'}`}
                  >
                    {article.is_generated ? 'AI-Updated' : 'Original'}
                  </span>
                </div>
                <div
                  className="article-preview"
                  dangerouslySetInnerHTML={{
                    __html: article.content.substring(0, 200) + '...',
                  }}
                />
                <div className="article-footer">
                  <Link to={`/articles/${article.id}`} className="read-more">
                    Read More →
                  </Link>
                  {article.source_url && (
                    <a
                      href={article.source_url}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="source-link"
                    >
                      Source
                    </a>
                  )}
                </div>
              </article>
            ))}
          </div>

          {pagination.total > pagination.per_page && (
            <div className="pagination-info">
              <p>
                Showing {articles.length} of {pagination.total} articles
              </p>
            </div>
          )}
        </>
      )}
    </div>
  );
}

export default ArticlesList;

