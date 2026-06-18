# Koshvayra Plugin Check

Date: 2026-06-12
Location checked: E:\Agentic AI plugin

## Summary

This folder contains a WordPress plugin named Koshvayra. It is a site-aware AI chat assistant that reads public WordPress content, builds searchable chunks, retrieves relevant context, and sends that context to NVIDIA's chat completions API.

Current plugin version: 1.3.2
Main plugin file: koshvayra.php
Upload package: koshvayra-1.3.2-upload.zip

## Main Features Found

- Floating frontend chat widget.
- Admin settings page under Settings > Koshvayra.
- NVIDIA API key setting.
- Public-content indexing for posts, pages, products, and custom post types.
- RAG-style chunk retrieval with heading, FAQ, table, and schema extraction.
- REST endpoints:
  - POST /wp-json/koshvayra/v2/chat
  - GET /wp-json/koshvayra/v2/search?q=...
- AJAX fallback endpoint:
  - wp_ajax_koshvayra_ask
  - wp_ajax_nopriv_koshvayra_ask
- Optional auto training every 6 hours.
- Cache refresh after public content/site title/site description changes.
- Optional headless frontend CORS support for approved origins.
- Frontend conversation history stored in browser sessionStorage.
- Configurable widget colors, position, width, border radius, avatars, quick actions, and powered-by footer.

## File Structure

- koshvayra.php: Plugin bootstrap, constants, activation/deactivation hooks, class loader.
- includes/class-koshvayra-settings.php: Admin settings, API key, appearance, headless origins, auto training setting.
- includes/class-koshvayra-api.php: REST/AJAX handlers, indexing, chunking, retrieval, rate limiting, NVIDIA API calls.
- includes/class-koshvayra-chat.php: Frontend widget render and localized JS data.
- assets/js/chat.js: Chat widget UI, REST-first request flow, AJAX fallback, session history.
- assets/css/chat.css: Widget styling.
- README.md: Plugin description, installation, changelog.
- LICENSE: GPLv2 or later.
- koshvayra-1.3.1-upload.zip and koshvayra-1.3.2-upload.zip: WordPress upload packages.
- omashri-integration: Folder exists but appears empty.

## Checks Run

- PHP syntax check passed for all PHP files.
- Version is consistent between koshvayra.php and README.md: 1.3.2.
- Upload ZIP 1.3.2 contains the expected plugin files under koshvayra/.
- No TODO, FIXME, var_dump, print_r, console.log, or error_log debug markers were found by the quick scan.
- The folder is not currently a Git repository.

## Notes / Risks

- The plugin source is not under Git version control, so change history will depend on manual logs unless a repo is initialized.
- REST routes use permission_callback __return_true, then validate nonce/origin inside the callbacks. That can work, but it should be tested carefully for unauthorized access behavior.
- Rate limiting uses IP/user-agent fingerprinting and checks X-Forwarded-For first. On servers where that header is not trusted/sanitized, visitors may bypass rate limits by spoofing it.
- API key is stored in a WordPress option and displayed back into a password field. This is normal for many plugins but should be treated as sensitive admin-only data.
- The system prompt forces English-only replies. If multilingual support is needed, this is a product limitation to change.
- omashri-integration folder is empty, but settings mention https://omashri.vercel.app as an example allowed origin. Headless integration may be planned but not included here.
- There is no automated test suite or build config in this folder.

## Suggested Next Steps

1. Install koshvayra-1.3.2-upload.zip on a local WordPress site and test activation.
2. Configure NVIDIA API key under Settings > Koshvayra.
3. Test frontend chat, REST chat endpoint, REST search endpoint, and AJAX fallback.
4. Test headless access only after adding an approved origin.
5. Harden rate limiting by trusting X-Forwarded-For only behind a known proxy.
6. Initialize Git in this plugin folder if ongoing development will continue.
