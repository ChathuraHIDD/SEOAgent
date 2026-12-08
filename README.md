# SEOAgent

An autonomous, Claude-powered SEO specialist for WordPress and WooCommerce. It runs inside your site as a plugin and works around the clock. It monitors rankings, audits the site, studies competitors, rewrites what needs improving, measures the results, and learns from them. Every change is logged and can be undone.

## Standalone app (any website, no plugin)

The `app/` folder is a separate dashboard that manages many websites at once. Enter a domain and an access key, and the agent connects and starts working on that site.

```bash
cd app
composer install
./start.sh            # dashboard on http://127.0.0.1:8787 + the 24/7 worker
./start.sh stop
```

1. Open the dashboard and create a password.
2. In **Settings**, paste your Anthropic API key. Add Google Search Console, Bing, PageSpeed and DataForSEO keys if you have them.
3. Choose **Add website** and type the domain. The app detects the platform and asks for the right kind of access:

| Platform | Access | What the agent can do |
|---|---|---|
| WordPress / WooCommerce | Username + application password (Users › Profile › Application Passwords) | Edits titles, meta (Rank Math), copy, short descriptions and image alt text; creates drafts |
| Shopify | Store address + Admin API token from a custom app (`read/write_products`, `read/write_content`, `read/write_files`) | Edits products, collections, pages, SEO title and description, and image alt text; creates hidden draft pages |
| Any other site | None | Read-only: audit, monitoring, competitors, and ready-to-paste recommendations |

4. Click **Connect & start**. The first audit runs right away.

New sites begin in **review mode**: every change waits under *To review* until you approve it. Turn on **Automatic mode** in the site's Settings tab to let it apply changes up to the risk level you choose. Data and encrypted credentials are stored in `app/data/`. Set `SEO_AGENT_DATA` to keep them somewhere else. The dashboard listens on 127.0.0.1 only. To use it remotely, put it behind HTTPS.

## What it does

| Area | How |
|---|---|
| **Monitoring** | Imports daily clicks, impressions, CTR and position from Google Search Console and Bing Webmaster Tools. Flags pages that lose traffic beyond the site-wide trend and sends them to the optimizer first. Emails you if traffic drops site-wide. |
| **Competitors** | Tracks your rankings and your competitors' rankings each week (DataForSEO, optional). Crawls competitor sitemaps and pages politely, respecting robots.txt, and spots new competitor pages. Claude then turns this into weaknesses to exploit, ranking gaps and keyword assignments. |
| **Keywords** | Finds commercial keywords (volume, CPC, intent, difficulty), rising queries and underserved demand. Assigns each keyword to exactly one page so your pages don't compete with each other. |
| **On-page** | Writes SEO titles, meta descriptions, H1s, product short descriptions, collection intros, page copy, FAQs and related links. Writes image alt text by looking at the images. Covers products, pages, posts and product categories. |
| **Technical** | Checks for broken links, HTTP errors, noindex, canonicals, H1s, title length, structured data, viewport, thin or duplicate content, duplicate titles, orphan pages, index coverage (URL Inspection API), sitemap and robots.txt, HTTPS, the "discourage search engines" setting, and Core Web Vitals (LCP/INP/CLS). |
| **Content** | Finds content gaps and writes complete **draft** pages for them. Drafts are never published automatically. |
| **AI search** | Outputs FAQPage, Organization/WebSite and Product brand schema. Serves `/llms.txt`. Lets AI *search* crawlers (ChatGPT Search, Perplexity, Claude) cite you, with a separate switch for *training* crawlers. Pushes changed pages to Bing via IndexNow; Bing also feeds ChatGPT Search and Copilot. |
| **Learning** | Measures each change after 14 and 28 days against its baseline, adjusted for the site-wide trend. Rolls back changes that hurt. Claude turns the evidence into a site-specific playbook, which it reads before every later optimisation. |
| **Languages** | Detects each page's language (WPML, Polylang or the site locale). Writes in that language and only links between pages of the same language. Word counts and duplicate detection work for every script, including Sinhala, Tamil, Arabic and CJK. |

## Safeguards

- **Off and in dry-run mode until you turn it on.**
- **Tiered autonomy.** Low-risk fields (alt text, meta descriptions, FAQs, related links) apply automatically. SEO titles, page copy, headings and URL slugs wait for one-click approval. You choose the cut-off.
- **Full undo.** The original value is stored for every change. You can undo one change, or everything from the last 24 hours with the emergency button. Content edits also create normal WordPress revisions.
- **Limits.** A daily cap on automatic changes, a per-page cooldown, protected page IDs, and a daily AI-call limit plus a monthly USD budget.
- **Validation.** Length limits and banned phrases are enforced. Rewrites that delete content, links or images are rejected. If someone edits a field after a change was proposed, the agent skips it rather than overwriting their edit.
- **Auto-revert.** Changes that measurably reduce clicks and rankings are rolled back automatically.
- **Compatibility.** Works with Yoast, Rank Math, SEOPress or AIOSEO, or uses its own fields when none is installed.

## Install

1. Build the zip (needs PHP 8.1+ and [Composer](https://getcomposer.org)):
   ```bash
   ./seo-agent/bin/build-zip.sh
   ```
2. In WordPress, go to **Plugins › Add New › Upload Plugin**, upload `dist/seo-agent.zip`, and activate it.
3. Open **SEO Agent › Settings**:
   - **Anthropic API key**: create one at [platform.claude.com](https://platform.claude.com). This is the only required key.
   - **Brand**: describe your business and brand voice. Every piece of copy follows these rules.
   - **Google Search Console** (strongly recommended): create a Google Cloud service account, enable the *Google Search Console API*, paste the JSON key, and add the service account's email as a *Full* user of your property.
   - **Bing Webmaster API key**, **PageSpeed key** and **DataForSEO** are optional.
   - **Competitors** and **seed keywords**.
4. Turn on **Agent enabled**. Leave **Dry-run** on for the first week and review the **Approvals** page. Turn dry-run off once you're happy with the quality.

### Run it 24/7 (recommended)

WP-Cron only runs when someone visits the site. For dependable round-the-clock operation, add a server cron job:

```cron
*/15 * * * * wp --path=/var/www/html seo-agent tick
```

Other commands: `wp seo-agent run <monitor|audit|optimize|evaluate|competitors|strategy|performance>`, `wp seo-agent status`, `wp seo-agent revert <id>`, `wp seo-agent revert-since 24`.

## Schedule

| Agent | Every | Job |
|---|---|---|
| Monitor | day | Import Search Console and Bing data; detect drops |
| Auditor | 6 hours | Technical crawl in batches of 40 pages |
| Optimizer | 3 hours | Improve the 4 highest-value pages and 1 collection |
| Evaluator | day | Measure results, auto-revert, update the playbook |
| Competitors | week | Rank tracking, competitor crawl, analysis |
| Strategist | week | Keywords, trends, cannibalisation, content gaps, drafts, llms.txt |
| Performance | week | Core Web Vitals on the home page and top templates |

## Costs

With Claude Opus 5.5 and the default limits (150 calls a day, $100 a month), a typical store spends **$30–100 a month** on AI. Set a hard ceiling with *Monthly AI budget*. Claude Sonnet 5.5 costs about half as much.

## Development

```bash
cd seo-agent && composer install && cd ..
./tests/run.sh   # lint + offline tests (no WordPress, network or API cost)
```

Code layout (`seo-agent/includes/`):

- `Agents/`: Monitor, Auditor, Optimizer, Evaluator, CompetitorAnalyst, Strategist, PerformanceMonitor, KeywordMap
- `Sources/`: Google Search Console, Bing Webmaster, PageSpeed Insights, IndexNow, DataForSEO
- `Frontend/`: meta, FAQ, related links and schema output; robots.txt rules and llms.txt
- `Admin/`: dashboard, approvals, change log, issues, settings
- `ChangeManager.php`: the single gateway for every change (tiers, validation, undo)
- `SeoFields.php`: read/write adapter for Yoast, Rank Math, SEOPress, AIOSEO or native fields
- `Llm.php`: Claude client (official Anthropic PHP SDK, structured outputs, refusal fallbacks, budget guard)
