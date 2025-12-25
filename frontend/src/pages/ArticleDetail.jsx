import { useState, useEffect } from 'react';
import { useParams, Link } from 'react-router-dom';
import { articleService } from '../services/api';
import './ArticleDetail.css';

function ArticleDetail() {
  const { id } = useParams();
  const [article, setArticle] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  useEffect(() => {
    fetchArticle();
  }, [id]);

  const fetchArticle = async () => {
    try {
      setLoading(true);
      setError(null);
      const data = await articleService.getById(id);
      setArticle(data.data);
      
      // Debug: Log article data
      if (data.data) {
        const contentLength = data.data.content ? data.data.content.length : 0;
        const textLength = data.data.content ? data.data.content.replace(/<[^>]*>/g, '').length : 0;
        console.log(`Article ${id} - Content length: ${contentLength} chars, Text length: ${textLength} chars`);
        
        if (textLength < 500) {
          console.warn(`⚠️ Article ${id} has short content (${textLength} chars) - might be an excerpt. Consider re-scraping.`);
        }
        
        if (data.data.references) {
          console.log('Article references:', data.data.references);
          console.log('Competitor references:', data.data.references.filter(ref => ref.type === 'competitor'));
        }
      }
    } catch (err) {
      setError(err.message || 'Failed to fetch article');
      console.error('Error fetching article:', err);
    } finally {
      setLoading(false);
    }
  };

  if (loading) {
    return (
      <div className="article-detail-container">
        <div className="loading">Loading article...</div>
      </div>
    );
  }

  if (error) {
    return (
      <div className="article-detail-container">
        <div className="error">Error: {error}</div>
        <Link to="/articles" className="back-link">
          ← Back to Articles
        </Link>
      </div>
    );
  }

  if (!article) {
    return (
      <div className="article-detail-container">
        <div className="error">Article not found</div>
        <Link to="/articles" className="back-link">
          ← Back to Articles
        </Link>
      </div>
    );
  }

  return (
    <div className="article-detail-container">
      <Link to="/articles" className="back-link">
        ← Back to Articles
      </Link>

      <article className="article-detail">
        <header className="article-detail-header">
          <div className="article-meta">
            <span
              className={`badge ${article.is_generated ? 'badge-ai' : 'badge-original'}`}
            >
              {article.is_generated ? 'AI-Updated' : 'Original'}
            </span>
            {article.created_at && (
              <span className="article-date">
                {new Date(article.created_at).toLocaleDateString('en-US', {
                  year: 'numeric',
                  month: 'long',
                  day: 'numeric',
                })}
              </span>
            )}
          </div>
          <h1 className="article-detail-title">{article.title}</h1>
          {article.source_url && (
            <a
              href={article.source_url}
              target="_blank"
              rel="noopener noreferrer"
              className="source-link"
            >
              View Original Source →
            </a>
          )}
        </header>

        <div
          className="article-content"
          dangerouslySetInnerHTML={{ __html: article.content }}
        />

        {article.references && article.references.length > 0 && (
          <footer className="article-references">
            <h3>References</h3>
            
            {/* Separate original and competitor references */}
            {article.references.filter(ref => ref.type === 'original').length > 0 && (
              <div className="reference-group">
                <h4>Original Source</h4>
                <ul>
                  {article.references
                    .filter(ref => ref.type === 'original')
                    .map((ref, index) => (
                      <li key={`original-${index}`}>
                        {ref.url ? (
                          <a
                            href={ref.url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="ref-link"
                          >
                            {ref.title || ref.url}
                          </a>
                        ) : (
                          <span>{ref.title || 'Original Source'}</span>
                        )}
                      </li>
                    ))}
                </ul>
              </div>
            )}

            {article.references.filter(ref => ref.type === 'competitor').length > 0 && (
              <div className="reference-group">
                <h4>Competitor Articles (Referenced for Enhancement)</h4>
                <ul>
                  {article.references
                    .filter(ref => ref.type === 'competitor')
                    .map((ref, index) => (
                      <li key={`competitor-${index}`} className="competitor-ref">
                        {ref.url ? (
                          <a
                            href={ref.url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="ref-link competitor-link"
                          >
                            {ref.title || ref.url}
                            <span className="external-icon"> ↗</span>
                          </a>
                        ) : (
                          <span>{ref.title || 'Competitor Article'}</span>
                        )}
                      </li>
                    ))}
                </ul>
              </div>
            )}

            {/* Fallback for references without type */}
            {article.references.filter(ref => !ref.type || (ref.type !== 'original' && ref.type !== 'competitor')).length > 0 && (
              <div className="reference-group">
                <h4>Other References</h4>
                <ul>
                  {article.references
                    .filter(ref => !ref.type || (ref.type !== 'original' && ref.type !== 'competitor'))
                    .map((ref, index) => (
                      <li key={`other-${index}`}>
                        {ref.url ? (
                          <a
                            href={ref.url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="ref-link"
                          >
                            {ref.title || ref.url}
                          </a>
                        ) : (
                          <span>{ref.title || 'Reference'}</span>
                        )}
                        {ref.type && (
                          <span className="ref-type"> ({ref.type})</span>
                        )}
                      </li>
                    ))}
                </ul>
              </div>
            )}
          </footer>
        )}
      </article>
    </div>
  );
}

export default ArticleDetail;

