# Signature CRM

Self-hosted SEO & website-change CRM for Signature Group of Companies (PHP 7.4+ / MySQL).

- Login with admin / user roles, per-user website access
- Dashboard: Search Console clicks, impressions, CTR, position; GA4 total & organic sessions, channels
- Keywords & landing pages (top 250, CSV export), optional DataForSEO keyword/backlink snapshot
- Daily change crawl: new/removed sitemap URLs, title, meta description, H1, canonical, robots, HTTP status, content
- Email change report, activity log, encrypted API secrets
- Data sources: Google service account (Search Console API + GA4 Data API) or Windsor.ai API key

Install: upload, open `install.php`, then delete it. Daily cron: `php cron/run.php all`.
Full Turkish guide: KURULUM.md
