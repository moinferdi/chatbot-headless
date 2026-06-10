# Chatbot — TYPO3 v13 Headless Chatbot Extension

LLM-powered chatbot widget for headless TYPO3 v13 + Nuxt 3.
Bring Your Own Key (BYOK), OpenWebUI-first design, OpenAI-compatible.

The extension ships a single Site Set (`moinferdi/chatbot-headless`) that outputs
JSON configuration for a Nuxt/Vue 3 frontend. The API key is held server-side
in the PSR-15 middleware proxy — **never** in any JSON response.

## Features

- **Secure by design** — API key never reaches the browser; all chat traffic
  proxies through a PSR-15 frontend middleware
- **Two placement modes** — show globally on every page (`page.chatbot` node),
  *or* drop a `chatbot_widget` content element on specific pages
- **CORS with allow-list** — explicit origins only, never `*`; optional BFF
  proxy topology with shared-secret auth
- **Per-site configuration** — settings live on your site's root page (TCA fields
  on `pages`), naturally scoped per site
- **Multi-language** — translatable start message via page language overlays;
  UI labels resolved server-side and shipped in JSON
- **Themable** — colors and position via CSS variables (`--cb-*`), set from
  the backend. Vue component maps config to style
- **OpenAI-compatible endpoint** — works with OpenWebUI, OpenAI, Azure OpenAI,
  Ollama, and any backend that speaks `/api/chat/completions`

## Requirements

- TYPO3 **v13.4 LTS** (Composer-based installation)
- PHP 8.2 or 8.3
- `friendsoftypo3/headless` ^4.0
- A running OpenWebUI (or OpenAI-compatible) instance accessible over HTTPS
- An API key from your OpenWebUI instance (*Settings → Account*)

## Quick Start

### 1. Install

```bash
composer require moinferdi/chatbot
```

### 2. Assign the Site Set

*Site Management → Sites → (your site) → Sets* — add `moinferdi/chatbot-headless`.

This automatically pulls in `friendsoftypo3/headless` and `moinferdi/chatbot`.

### 3. Configure the root page

Open your site's root page in the Page module. You'll see a **Chatbot** tab with:

- Enable / Show everywhere
- OpenWebUI Base URL (e.g. `https://chat.example.com`)
- Model ID (e.g. `gpt-4o`, `llama3.2:3b`)
- **API Key** (stored server-side, never exposed)
- Colors & position
- Start message (translatable per language)

### 4. Configure CORS origins

In *Site Settings* → Chatbot category, set **Allowed CORS Origins** to your Nuxt
frontend URL(s): `https://nuxt.example.com,http://localhost:3000`

(The headless extension's `frontendBase` is automatically included.)

### 5. Drop the Vue component into Nuxt

Copy `Resources/Private/Frontend-Examples/ChatWidget.vue` into your Nuxt project
as `ChatWidget.client.vue`. See the [Frontend Examples README](Resources/Private/Frontend-Examples/README.md)
for full integration.

### 6. Minimal integration story ✓

A developer needs only four steps: `composer require`, assign Site Set,
fill root-page fields + allowed origins, drop the Vue component.

## How the proxy works

```
Browser (Nuxt)  →  POST /chatbot/api/chat (cross-origin, NO key)
                       ↓
                ChatProxyMiddleware (PSR-15 frontend)
                  • Validates Origin against CORS allow-list
                    (or validates X-Chatbot-Server-Secret for BFF topology)
                  • Resolves API key from root page, server-side
                  • Calls OpenWebUI: POST {baseUrl}/api/chat/completions
                       ↓
                Returns JSON { content: "...", role: "assistant" }
```

The API key is **read from the site root page record** inside the middleware.
It is **never** returned to the browser, present in page source, network tabs,
or JavaScript code. **No** JSON response from the page or content element API
ever contains the key.

## Configuration

### Root page fields (TCA on `pages`, visible only on site root pages)

| Field | Description |
|-------|-------------|
| `tx_chatbot_enabled` | Master toggle for this site |
| `tx_chatbot_everywhere` | Show on every page vs. content-element only |
| `tx_chatbot_base_url` | OpenWebUI base URL (must be HTTPS) |
| `tx_chatbot_model` | Model ID |
| `tx_chatbot_api_key` | API key (masked, supports `%env(VAR)%`) |
| `tx_chatbot_color_primary` | Primary accent color |
| `tx_chatbot_color_background` | Panel background |
| `tx_chatbot_color_text` | Text color |
| `tx_chatbot_position` | Widget position: bottom-right / bottom-left |
| `tx_chatbot_start_message` | Greeting text (language-aware) |

### Site Set settings

Configured in the Site Settings backend module:

| Setting | Category | Description |
|---------|----------|-------------|
| `chatbot.enabled` | Classic set | Master toggle |
| `chatbot.openWebUiBaseUrl` | Classic set | Fallback base URL |
| `chatbot.defaultModel` | Classic set | Fallback model |
| `chatbot.color.primary` | Classic set | Fallback primary color |
| `chatbot.color.background` | Classic set | Fallback background |
| `chatbot.color.text` | Classic set | Fallback text color |
| `chatbot.position` | Classic set | Fallback position |
| `chatbot.allowedOrigins` | Headless set | Comma-separated CORS origins |
| `chatbot.requireServerSecret` | Headless set | Require secret header (Topology B) |
| `chatbot.serverSecret` | Headless set | Shared secret for BFF proxy |

### Environment variable for API key

Use `%env(CHATBOT_API_KEY)%` in the API key field. The extension resolves
this at runtime via `getenv()`.

## JSON output

### Page node (global widget, "Show on every page")

```json
{
  "page": {
    "chatbot": {
      "enabled": true,
      "endpoint": "/chatbot/api/chat",
      "model": "llama3.2:3b",
      "startMessage": "Hello! How can I help?",
      "position": "bottom-right",
      "colors": { "primary": "#4F9EF7", "background": "#ffffff", "text": "#1a1a1a" },
      "labels": { "title": "Chat Assistant", "placeholder": "Type your message…", … }
    }
  }
}
```

When disabled: `{ "chatbot": { "enabled": false } }`

### Content element JSON

```json
{
  "id": 42,
  "type": "chatbot_widget",
  "appearance": { … },
  "content": {
    "endpoint": "/chatbot/api/chat",
    "model": "llama3.2:3b",
    "startMessage": "Hello!",
    "position": "bottom-right",
    "colors": { "primary": "#4F9EF7", "background": "#ffffff", "text": "#1a1a1a" },
    "labels": { "title": "Chat Assistant", … }
  }
}
```

When `page.chatbot.enabled` is `true`, the frontend must skip rendering any
`chatbot_widget` content element on that page to avoid duplicates.

## Network topologies

| Topology | Flow | CORS on TYPO3 | Secret header |
|----------|------|---------------|---------------|
| **A: Direct** | Browser → TYPO3 endpoint | Required | None |
| **B: BFF proxy** | Browser → Nuxt Nitro → TYPO3 | Not needed | Required |

Topology B hides TYPO3's hostname and centralizes rate-limiting. See the
Frontend Examples README for a Nitro server route example.

## Nuxt 3 integration

See `Resources/Private/Frontend-Examples/README.md` for:

- Vue 3 `ChatWidget.vue` reference component (props mirror JSON config)
- Content element mapping with `nuxt-typo3` SDK or manual switching
- Global layout widget via `page.chatbot` node
- Topology A vs. B setup
- SSR-safety (`ClientOnly` / `.client.vue` suffix)
- Troubleshooting (CORS, preflight, proxy IPs, rate limiting)

## Multi-language

- **Start message**: per-language. Every site language gets a built-in localized
  default greeting (shipped via XLIFF). To customize, translate the site root page.
- **UI labels**: resolved server-side via LanguageService per request language;
  shipped in JSON — no XLIFF access needed on the Nuxt side.
- **Connection settings are shared**: API key, base URL, model, colors, position
  are site-wide (`l10n_mode=exclude`) — configure once on the default-language root page.
- **Fallback chain**: language overlay value → default-language value → XLIFF default.

## Security

- API key **never** reaches the client or appears in any JSON response
- CORS allow-list with explicit origins — never `*`
- Optional server-secret lockdown for Topology B (`chatbot.requireServerSecret`)
- Rate limiting keyed on real client IP (configure TYPO3 `reverseProxyIP`
  when behind a CDN/proxy)
- HTTPS upstream enforced
- Input validation (message count, length, role whitelist)
- API key field supports `%env()%` to keep secrets out of the database
- All error responses include CORS headers (debuggable in browser devtools)
- Vue component renders model output as text only (`{{ }}`, never `v-html`)
- `Cache-Control: no-store` on all endpoint responses

## Cache considerations

- Chatbot config travels inside cached page JSON — same semantics as any
  page content. Changing root-page chatbot fields requires a frontend cache clear.
- Headless setups often add a CDN layer — document purge implications.
- The chat endpoint itself is never cacheable by intermediaries.

## Development

### Running Tests

```bash
composer test
```

### Static Analysis

```bash
composer phpstan
```

## License

MIT
