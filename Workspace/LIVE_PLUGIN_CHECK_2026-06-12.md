# Live Koshvayra Plugin Check

Date: 2026-06-12
Site: https://guitar.pyaai.com/

## Result

Latest Koshvayra 1.3.2 is uploaded and active when the page is cache-busted.

However, the normal homepage URL is still serving cached old Koshvayra 1.3.0 frontend HTML/assets.

## Evidence

Normal homepage:
- URL: https://guitar.pyaai.com/
- Koshvayra assets still show:
  - wp-content/plugins/koshvayra-1.3.0-upload-20260526-114532/assets/css/chat.css?ver=1.3.0
  - wp-content/plugins/koshvayra-1.3.0-upload-20260526-114532/assets/js/chat.js?ver=1.3.0
- koshvayraData is missing:
  - rest_nonce
  - rest_chat_url
  - rest_search_url

Cache-busted homepage:
- URL pattern: https://guitar.pyaai.com/?koshvayra_check=TIMESTAMP
- Koshvayra assets show:
  - wp-content/plugins/koshvayra/assets/css/chat.css?ver=1.3.2
  - wp-content/plugins/koshvayra/assets/js/chat.js?ver=1.3.2
- koshvayraData includes:
  - rest_nonce
  - rest_chat_url
  - rest_search_url

Endpoint checks using latest page nonce:
- REST chat empty question: 400 koshvayra_empty_question. This is expected and confirms the route/nonce path works without making an AI API call.
- REST search for `guitar`: 200 success with results.
- AJAX empty question: 400 Please provide a question. This is expected and confirms fallback path works.

Rendered browser check:
- Latest cache-busted widget opened successfully.
- Latest script loaded: wp-content/plugins/koshvayra/assets/js/chat.js?ver=1.3.2
- No browser console errors observed.
- Screenshot saved: guitar-latest-widget-open.png

## Remaining Issues

1. Public homepage cache must be purged.
   The default URL still serves old 1.3.0 widget files, so normal visitors may still get the stale widget and stale nonce behavior.

2. Widget copy is still generic.
   Current quick actions are `View Pricing` and `Contact Sales`, which do not match a custom guitar website well.

3. Widget overlaps content on desktop/mobile when opened.
   It is functional, but it covers product images and links. Consider reducing width on this theme, using left/right position rules, or adding a less intrusive mobile layout.

4. REST search exists but is not used by the visible widget search box.
   The search box filters local help topics only; it does not display website search results from `/wp-json/koshvayra/v2/search`.

## Recommended Next Actions

1. Purge all caches:
   - WordPress cache plugin
   - Hosting/server cache
   - CDN cache if active
   - Browser cache during testing

2. Recheck https://guitar.pyaai.com/ without query string and confirm assets are `?ver=1.3.2`.

3. Customize quick actions/help topics for the guitar site.

4. Test one real chat question after cache purge and NVIDIA API key confirmation.
