# Koshvayra 1.4.0 Implementation Report

Date: 2026-06-12
Package: E:\Agentic AI plugin\koshvayra-1.4.0-upload.zip

## Goal

Improve Koshvayra based on current AI chatbot patterns while keeping it reusable across any WordPress site. The plugin should adapt to the installed site's title, public pages, posts, products, and custom post types instead of hardcoding one business/domain.

## Completed Changes

### Site-adaptive behavior

- Replaced generic fixed quick actions with adaptive defaults generated from site title and recently modified public content.
- Added adaptive welcome message when admin leaves the field blank.
- Added adaptive help topics based on the installed site's public content.
- Kept admin override fields so each site can customize assistant name, status, welcome text, quick actions, help topics, and message shortcuts.

### Admin controls

- Added assistant behavior settings:
  - Assistant name
  - Assistant status
  - Welcome message
  - Reply language mode: site language, visitor language, or English only
  - Unknown-answer fallback text
- Added widget content settings:
  - Quick actions
  - Help topics
  - Message shortcuts
- Added answer experience settings:
  - Show website search results in widget
  - Return source links with AI answers
- Added lead capture toggle and recipient email field for future handoff workflow.
- Added trusted proxy header toggle for safer rate limiting.
- Added knowledge status card showing indexed documents and chunks.
- Added manual Rebuild Knowledge Index button.

### REST/API improvements

- Added cache-safe config endpoint:
  - GET /wp-json/koshvayra/v2/config
- Moved REST route access validation into permission_callback for chat/search routes.
- Kept headless-origin support for approved origins.
- Added answer source payloads when source links are enabled.
- Added no-context fallback behavior to avoid hallucinating site facts.
- Hardened rate limiting so X-Forwarded-For is trusted only when explicitly enabled.

### Frontend widget improvements

- Added runtime nonce/config refresh so cached pages can recover from stale nonce errors.
- Connected the widget search box to the real site search endpoint.
- Added website search result cards in the Help tab.
- Added source links under AI answers.
- Added optional lead/contact quick action when lead capture is enabled.
- Improved default prompts so they are not tied to one industry.
- Improved mobile panel sizing and source/search result styling.

### Packaging/versioning

- Updated plugin version to 1.4.0.
- Updated README stable tag and changelog.
- Created upload package:
  - E:\Agentic AI plugin\koshvayra-1.4.0-upload.zip

## Verification

- PHP syntax check passed for all plugin PHP files.
- JavaScript syntax check passed for assets/js/chat.js.
- ZIP package contents verified.

Local PHP emitted a warning that openssl is already loaded. This is a local PHP configuration warning, not a plugin syntax failure.

## Important Notes

- The plugin remains site-neutral. It will adapt to a guitar website, tourism website, ecommerce site, service site, or blog through indexed public WordPress content.
- Lead capture currently adds guided prompt behavior and admin settings. Actual email/CRM submission can be added as the next workflow.
- After uploading 1.4.0 to live, purge all caches so old JS/CSS/nonces are not served.

## Recommended Live Test After Upload

1. Upload and activate koshvayra-1.4.0-upload.zip.
2. Purge WordPress, hosting, and CDN cache.
3. Confirm homepage loads assets with ?ver=1.4.0.
4. Open Koshvayra settings and click Rebuild Knowledge Index.
5. Confirm document/chunk counts are non-zero.
6. Test widget search with a real site keyword.
7. Ask one real site question and confirm sources appear under the answer.
