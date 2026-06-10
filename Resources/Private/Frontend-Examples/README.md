# Nuxt 3 Integration Guide — `moinferdi/chatbot-headless`

This directory contains reference frontend code for integrating the TYPO3 chatbot
in Nuxt 3 apps consuming the headless JSON API.

## Contents

- `ChatWidget.vue` — Vue 3 SFC reference component (props mirror the TYPO3 JSON config)

## Integration Steps

### 1. Copy the component

Copy `ChatWidget.vue` into your Nuxt 3 project's `components/` directory:

```
components/
  ChatWidget.client.vue   ← renamed with .client.vue suffix for SSR-safety
```

The `.client.vue` suffix ensures it only renders client-side (Nuxt auto-detects this).
Alternatively, wrap usage in `<ClientOnly>`.

### 2. Content element mapping (nuxt-typo3 SDK)

If you use the TYPO3 Association's `nuxt-typo3` Nuxt SDK, content elements
are mapped by naming convention. Register the chatbot CType:

```ts
// plugins/typo3-components.ts
export default defineNuxtPlugin(() => {
  const { registerComponent } = useT3Components()
  registerComponent('chatbot_widget', defineAsyncComponent(
    () => import('~/components/ChatWidget.client.vue')
  ))
})
```

The component receives the content element's `content` object as props:

```json
// From TYPO3 page JSON:
{
  "content": {
    "endpoint": "/chatbot/api/chat",
    "model": "llama3.2:3b",
    "startMessage": "Hello!",
    "position": "bottom-right",
    "colors": { "primary": "#4F9EF7", "background": "#ffffff", "text": "#1a1a1a" },
    "labels": { "title": "Chat Assistant", ... }
  }
}
```

### 3. Manual mapping (without nuxt-typo3)

Switch on `content.type` in your page template:

```vue
<template>
  <div v-for="ce in pageData.contentElements">
    <ChatWidget
      v-if="ce.type === 'chatbot_widget'"
      v-bind="ce.content"
    />
    <!-- other CType mappings -->
  </div>
</template>
```

### 4. Global widget placement (on every page)

When `page.chatbot.enabled` is `true`, render the widget in your default layout:

```vue
<!-- layouts/default.vue -->
<template>
  <div>
    <slot />
    <ClientOnly>
      <ChatWidget
        v-if="page?.chatbot?.enabled"
        v-bind="page.chatbot"
      />
    </ClientOnly>
  </div>
</template>

<script setup>
const { page } = useT3Page()  // nuxt-typo3 composable
// or from your own API client:
// const page = await useFetch('/api/page').data
</script>
```

When the global widget is active, the frontend SHOULD skip rendering any
`chatbot_widget` content elements on the same page to avoid duplicates.

### 5. Network Topologies

**Topology A — Direct (browser → TYPO3):**
- The widget's `endpoint` prop points directly to the TYPO3 chat endpoint
  (e.g. `https://typo3.example.com/chatbot/api/chat`)
- TYPO3 Site Setting `chatbot.allowedOrigins` must include your Nuxt origin
  (e.g. `https://nuxt.example.com,http://localhost:3000`)
- No extra Nuxt configuration needed

**Topology B — BFF proxy (browser → Nuxt → TYPO3):**
- The widget's `endpoint` prop points to a Nuxt server route
  (e.g. `/api/chat`)
- The Nuxt server route forwards requests to TYPO3 server-side with a
  shared secret header

Nitro server route example (`server/api/chat.post.ts`):

```ts
export default defineEventHandler(async (event) => {
  const body = await readBody(event)

  const response = await fetch('https://typo3.example.com/chatbot/api/chat', {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'X-Chatbot-Server-Secret': useRuntimeConfig().chatbotServerSecret,
    },
    body: JSON.stringify(body),
  })

  // Forward status and headers
  setResponseStatus(event, response.status)
  setHeader(event, 'Content-Type', response.headers.get('Content-Type') || 'application/json')

  // For SSE streaming, return the raw response body
  if (response.headers.get('Content-Type')?.includes('text/event-stream')) {
    return response.body
  }

  return response.json()
})
```

In `nuxt.config.ts`:

```ts
export default defineNuxtConfig({
  runtimeConfig: {
    chatbotServerSecret: process.env.CHATBOT_SERVER_SECRET, // server-only
  },
})
```

On the TYPO3 side, the Site Setting `chatbot.requireServerSecret` must be `true`
and `chatbot.serverSecret` must match the Nuxt `chatbotServerSecret`.

### 6. Error / Loading UX

The reference component implements:
- **Pending state**: CSS typing dots while waiting for response
- **Streaming**: tokens appear progressively (`text/event-stream`)
- **Generic error**: displayed as a centered error bubble
- **Retry**: user can type a new message after error
- **Abort**: pressing Escape while loading aborts the request

### 7. Message rendering security

Model output is rendered as **text** using `{{ }}` (Vue text interpolation),
NEVER `v-html`. LLM output is untrusted by default.

## Proxy Endpoint API

The chat endpoint at `/chatbot/api/chat` (or the configurable `endpoint` prop value)
accepts:

```json
POST {endpoint}
Content-Type: application/json

{
  "messages": [
    { "role": "user", "content": "Hello!" }
  ],
  "model": "llama3.2:3b",
  "stream": false
}
```

Non-streaming response:
```json
{ "content": "Hello! How can I help?", "role": "assistant" }
```

Streaming response (`stream: true`) returns `text/event-stream` (SSE):
```
data: {"choices":[{"delta":{"content":"Hello"}}]}
data: [DONE]
```

Error responses (4xx/5xx):
```json
{ "error": "Human-readable message" }
```

## Troubleshooting

| Symptom | Likely cause | Fix |
|---------|-------------|-----|
| CORS error in browser console | Origin not in allow-list | Add your Nuxt URL to `chatbot.allowedOrigins` Site Setting |
| Preflight returns 204 without CORS headers | Origin not recognized | Verify the origin matches exactly (no trailing slash) |
| 403 from endpoint | Server-secret mismatch (Topology B) | Check `X-Chatbot-Server-Secret` header matches `chatbot.serverSecret` |
| 503 from endpoint | Chatbot not configured on site root page | Fill root page chatbot fields and assign site set |
| Rate limit (429) | Too many requests from same IP behind CDN | Configure `reverseProxyIP` in TYPO3, or use Topology B to share the limit |
