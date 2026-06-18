# Live Koshvayra 1.4.0 Deployment Check

Date: 2026-06-12
Site: https://guitar.pyaai.com/

## Result

Koshvayra 1.4.0 is now live and verified on the normal homepage.

## Checks Completed

### Homepage assets

Normal homepage now loads:

- wp-content/plugins/koshvayra/assets/css/chat.css?ver=1.4.0
- wp-content/plugins/koshvayra/assets/js/chat.js?ver=1.4.0

Old versions were not detected on the homepage:

- 1.3.0: not detected
- 1.3.2: not detected

### Frontend config

The page exposes the expected 1.4.0 config values:

- rest_config_url
- rest_chat_url
- rest_search_url
- rest_nonce
- search_results_enabled
- lead_capture_enabled

### REST routes

WordPress REST index exposes:

- /koshvayra/v2
- /koshvayra/v2/chat
- /koshvayra/v2/config
- /koshvayra/v2/search

### No-cost endpoint checks

Using the page nonce:

- GET /wp-json/koshvayra/v2/config: 200 success
- GET /wp-json/koshvayra/v2/search?q=guitar: 200 success with results
- POST /wp-json/koshvayra/v2/chat with empty question: 400 koshvayra_empty_question, expected behavior

### Rendered widget check

Browser-rendered widget opened successfully.

Confirmed:

- Script loaded with ?ver=1.4.0
- Widget opens without console errors
- Search box displays Website Matches from the live WordPress content
- Adaptive quick actions are site-specific:
  - Explore Nikospaisiosguitars
  - Show contact options
  - Ask about D-45 Custom 2020
  - Ask about OM-45 Custom

Screenshot saved:

- E:\Agentic AI plugin\Workspace\guitar-live-1.4.0-widget.png

## Remaining Recommendations

1. In WordPress admin, open Settings > Koshvayra and click Rebuild Knowledge Index once after deployment.
2. Test one real AI question after confirming the NVIDIA API key is configured.
3. Review generated search results for duplicate chunks; the current search is working, but duplicate results from the same page can be improved in a future patch.
4. Customize assistant name/welcome message only if the default adaptive text is not preferred.
