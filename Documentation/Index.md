# Chatbot Extension — Headless TYPO3 v13

LLM chatbot widget for headless TYPO3 v13 + Nuxt 3 — BYOK, OpenWebUI-first, proxy-backed.
Outputs JSON configuration; the API key is held server-side in the PSR-15 middleware.

## Features

- Chat widget for TYPO3 frontend pages (Nuxt / headless)
- Server-side proxy — API key never reaches the client or any JSON response
- CORS allow-list with explicit origins (never `*`), optional BFF shared-secret auth
- Rate limiting (20 req/min per IP, proxy-aware)
- Streaming and non-streaming responses
- Configurable per site (root page + Site Settings)
- Customizable colors and position via CSS variables (`--cb-*`)
- One Site Set: `moinferdi/chatbot-headless` (depends on `friendsoftypo3/headless` + `moinferdi/chatbot`)

## Requirements

- TYPO3 13.4+
- PHP 8.2 or 8.3
- `friendsoftypo3/headless` ^4.0
- OpenWebUI or OpenAI-compatible API endpoint

## Installation

```bash
composer require moinferdi/chatbot
```

## Configuration

### Site Set assignment

Assign `moinferdi/chatbot-headless` to your site in the TYPO3 backend
(*Site Management → Sites → (your site) → Sets*).
This automatically includes `friendsoftypo3/headless` and `moinferdi/chatbot`.

### Site Settings

The extension provides two layers of settings:

**Base set (`moinferdi/chatbot`):**
```yaml
settings:
  chatbot:
    enabled: true
    openWebUiBaseUrl: 'https://your-openwebui.example.com'
    defaultModel: 'gpt-4o'
    color:
      primary: '#4F9EF7'
      background: '#ffffff'
      text: '#1a1a1a'
    position: 'bottom-right'
```

**Headless set (`moinferdi/chatbot-headless`):**

| Setting | Type | Default | Description |
|---------|------|---------|-------------|
| `chatbot.allowedOrigins` | string | `""` | Comma-separated CORS origins |
| `chatbot.requireServerSecret` | bool | `false` | Require X-Chatbot-Server-Secret header |
| `chatbot.serverSecret` | string | `""` | Shared secret for BFF proxy topology |

### Root page fields

Each root page has a "Chatbot" tab with fields:

- **Enable Chatbot** — Toggle the widget on/off
- **Show Everywhere** — Display on all subpages
- **Base URL** — OpenWebUI/OpenAI-compatible API URL (must be HTTPS)
- **Model** — LLM model identifier
- **API Key** — Authentication key (use `%env(CHATBOT_API_KEY)%`)
- **Colors** — Primary, background, and text colors (TCA color pickers)
- **Position** — Widget placement (bottom-right or bottom-left)
- **Start Message** — Welcome message shown on first open.
  Per-language: translate the root page to override; each language has a
  built-in localized default.

### Environment variable for API key

```bash
CHATBOT_API_KEY=sk-…
```

Use `%env(CHATBOT_API_KEY)%` in the page properties API key field.

## JSON output shapes

### Page node (global widget)

```json
{
  "chatbot": {
    "enabled": true,
    "endpoint": "/chatbot/api/chat",
    "model": "llama3.2:3b",
    "startMessage": "Hello!",
    "position": "bottom-right",
    "colors": { "primary": "#4F9EF7", "background": "#ffffff", "text": "#1a1a1a" },
    "labels": { "title": "...", "placeholder": "...", "send": "...", "close": "...", "loading": "...", "error": "...", "errorEmpty": "...", "errorNetwork": "...", "errorDisabled": "...", "poweredBy": "..." }
  }
}
```

Disabled: `{"chatbot": {"enabled": false}}`

### Content element JSON

```json
{
  "id": 42,
  "type": "chatbot_widget",
  "content": {
    "endpoint": "/chatbot/api/chat",
    "model": "llama3.2:3b",
    "startMessage": "Hello!",
    "position": "bottom-right",
    "colors": { "primary": "#4F9EF7", "background": "#ffffff", "text": "#1a1a1a" },
    "labels": { … }
  }
}
```

### Double-render rule

When `page.chatbot.enabled` is `true`, the frontend must not render any
`chatbot_widget` content element on the same page — the global widget handles it.

## Nuxt integration

See `Resources/Private/Frontend-Examples/README.md` for:

- `ChatWidget.vue` reference component (props mirror JSON config, SSR-safe)
- Content element mapping with `nuxt-typo3` SDK (`registerComponent('chatbot_widget', …)`)
- Manual switch on `content.type` for projects without nuxt-typo3
- Global widget in the layout (`page.chatbot.enabled` check)
- Topology A (direct CORS) vs. Topology B (Nitro server route with shared secret)
- Troubleshooting (CORS errors, preflight, proxy IPs, rate limiting)

## API endpoint

`POST /chatbot/api/chat` — the PSR-15 middleware proxy.

### Request

```json
{
  "messages": [{"role": "user", "content": "Hello!"}],
  "model": "gpt-4o",
  "stream": false
}
```

### Response (non-streaming)

```json
{
  "content": "Hello! How can I help you?",
  "role": "assistant"
}
```

### Response (streaming)

When `"stream": true` — `text/event-stream` (SSE):

```
data: {"choices":[{"delta":{"content":"Hello"}}]}
data: [DONE]
```

### Error responses

All 4xx/5xx errors include CORS headers:

```json
{"error": "Human-readable message"}
```

### CORS behaviour

- **OPTIONS** requests receive 204 + CORS headers (preflight handled, no auth required)
- **POST** responses carry `Access-Control-Allow-Origin` with the matching allowed origin
- `Vary: Origin` header ensures correct CDN/browser caching

## Network topologies

| Topology | Flow | CORS required | Secret header |
|----------|------|---------------|---------------|
| **A: Direct** | Browser → TYPO3 endpoint | Yes (`allowedOrigins`) | No |
| **B: BFF proxy** | Browser → Nuxt server route → TYPO3 | No (server-to-server) | Yes (`X-Chatbot-Server-Secret`) |

Topology B requires `chatbot.requireServerSecret = true` on the TYPO3 side.
The Nuxt Nitro server route forwards the shared secret header.

## Rate limiting

20 requests per minute per IP address. Uses TYPO3's cache framework (separate from
page/content caches). Configure `reverseProxyIP` for CDN/proxy setups.

## Cache considerations

- Chatbot config in cached page JSON — clear frontend cache after changing root-page fields.
- Chat endpoint sends `Cache-Control: no-store` — never cacheable by CDNs/intermediaries.

## Multi-language

- **Start message**: per-language via page language overlay
- **UI labels**: resolved server-side per request language, shipped in JSON
- **Fallback chain**: language overlay → default language → XLIFF default
- **Connection settings**: shared across all languages (`l10n_mode=exclude`)
- **Model tone**: system message includes the current language when appropriate

## Security

- API key never in any JSON response (page, CE, or endpoint)
- CORS allow-list with explicit origins — never `*`
- Optional server-secret lockdown for Topology B
- HTTPS upstream enforced
- Input validation (message count ≤ 50, length ≤ 4000, role whitelist)
- `Cache-Control: no-store` on endpoint
- Vue component: `{{ }}` text interpolation only — never `v-html`
- All error responses include CORS headers (debuggable in browser devtools)

## Development

### Running tests

```bash
composer test
```

### Static analysis

```bash
composer phpstan
```

## License

MIT
