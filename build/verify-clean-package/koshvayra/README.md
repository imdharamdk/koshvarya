=== Koshvayra ===
Contributors: koshvayra
Tags: ai, chatbot, assistant, rag, nvidia
Requires at least: 6.0
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds a chat assistant that answers visitor questions using your public website content.

== Description ==

Koshvayra adds a site-aware AI assistant to the frontend. It automatically reads a site's published WordPress content, builds structured chunks, retrieves the most relevant context using RAG-style ranking, and sends that context to your configured AI provider (NVIDIA NIM, OpenAI, Anthropic, or Google AI).

The content cache is refreshed when public content, terms, or site title/description change.

= Features =

- Retrieval-Augmented Generation using published public WordPress content, used silently inside normal chat.
- Automatic structured content indexing across public posts, pages, products, and custom post types.
- Chunked retrieval with heading/FAQ/table/schema-aware extraction for stronger site-specific answers.
- Relevance ranking with query expansion, intent-aware scoring, and fallback context selection.
- REST API endpoints for chat and search:
  - `POST /wp-json/koshvayra/v2/chat`
  - `GET /wp-json/koshvayra/v2/search?q=...`
- Cache-safe runtime config endpoint:
  - `GET /wp-json/koshvayra/v2/config`
- Frontend widget uses REST-first transport with automatic AJAX fallback for compatibility.
- Adaptive default prompts generated from the installed site's title and published content.
- Optional source links with AI answers.
- Website search results inside the widget help tab.
- Admin controls for assistant name, welcome message, reply language, quick actions, help topics, source links, lead handoff, and trusted proxy headers.
- Manual knowledge index rebuild with indexed document/chunk status.
- Optional auto training mode that refreshes indexed website knowledge every 6 hours and shortly after content changes.
- Conversation history is kept only for the active browser tab/session and is cleared when the visitor leaves.
- Custom colors, widget position, width, border radius, and bot/user avatars.
- Responsive chat widget for desktop and mobile.
- Optional powered-by footer, disabled by default.
- Optional headless REST access for approved Astro, Next.js, or Vercel frontend origins.
- Nonce validation, input sanitization, output escaping, rate limiting, and transient caching.
- Uses WordPress-bundled jQuery and local plugin assets; no remote CDN libraries are loaded.

== Installation ==

1. Upload and activate the plugin in WordPress.
2. Go to **Settings > Koshvayra**.
3. Add your NVIDIA API key.
4. Open the website frontend and use the Koshvayra chat widget.

== Frequently Asked Questions ==

= What content does Koshvayra use? =

Koshvayra uses public published content only. Drafts, private posts, and private metadata are not exposed to visitors.

== Changelog ==

= 1.5.0 =

* Added AI provider abstraction for NVIDIA, OpenAI, Anthropic, and Google AI.
* Added provider-specific API key and model settings.
* Added tool-calling framework support for provider chat requests.
* Added foundation classes for embeddings, user memory, reflection, multi-agent workflows, and streaming.
* Updated plugin packaging for the 1.5.0 upload release.

= 1.4.0 =

* Added adaptive site-aware default prompts and welcome text.
* Added admin controls for assistant behavior, quick actions, help topics, source links, lead handoff, and reply language.
* Added cache-safe runtime config endpoint for nonce refresh.
* Added website search results inside the widget help tab.
* Added optional answer source links.
* Added manual knowledge index rebuild and index status in settings.
* Hardened REST permission callbacks and proxy-header rate-limit handling.
* Improved mobile widget sizing and source/search result styling.

= 1.3.2 =

* Added configurable headless REST access for approved frontend origins.
* Added CORS handling for Koshvayra REST routes when headless access is enabled.
* Kept normal WordPress nonce validation for theme-rendered widget requests.

= 1.3.1 =

* Added REST API routes for chat and semantic search (`/koshvayra/v2/chat`, `/koshvayra/v2/search`).
* Switched frontend request flow to REST-first with fallback to existing `admin-ajax` transport.
* Refactored chat request handling into a shared backend path used by both REST and AJAX.

= 1.3.0 =

* Upgraded indexing to structured chunk-based RAG retrieval.
* Added heading/FAQ/table/schema extraction from website content.
* Improved relevance ranking with intent-aware scoring and query expansion.
* Improved fallback context behavior for broader site coverage.
* Removed external Google Fonts dependency from chat CSS.

= 1.2.1 =

* Added optional auto training mode with scheduled and change-triggered knowledge refresh.

= 1.1.0 =

* Added site-aware retrieval, frontend chat controls, security checks, and transient caching.
