<template>
  <!--
    ChatWidget.vue — Reference Vue 3 component for the moinferdi/chatbot headless widget.

    SSR-safety: this component MUST be client-only. Use <ClientOnly> in Nuxt,
    or name it ChatWidget.client.vue (Nuxt auto-detects .client.vue suffix).

    Props mirror the JSON config node shipped by TYPO3 (NEVER the API key):
    {
      endpoint: string,
      model: string,
      startMessage: string,
      position: 'bottom-right' | 'bottom-left',
      colors: { primary, background, text },
      labels: { title, placeholder, send, close, loading, error, errorEmpty, errorNetwork, errorDisabled, poweredBy }
    }

    CSS variables (--cb-*) match the classic Fluid widget exactly,
    so chatbot.css can be reused as a starting point.
  -->
  <div
    v-if="visible"
    :class="['cb-widget', `cb-widget--${position}`]"
    :class="{ 'cb-widget--open': isOpen }"
    role="region"
    :aria-label="labels.title"
    :style="cssVars"
  >
    <!-- Launcher button -->
    <button
      class="cb-launcher"
      :aria-label="labels.launcher ?? 'Open chat'"
      :aria-expanded="isOpen"
      aria-controls="cb-panel"
      @click="toggle"
    >
      <svg
        v-show="!isOpen"
        class="cb-launcher__icon cb-launcher__icon--open"
        viewBox="0 0 24 24" fill="none" stroke="currentColor"
        stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
      >
        <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
      </svg>
      <svg
        v-show="isOpen"
        class="cb-launcher__icon cb-launcher__icon--close"
        viewBox="0 0 24 24" fill="none" stroke="currentColor"
        stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
      >
        <line x1="18" y1="6" x2="6" y2="18" />
        <line x1="6" y1="6" x2="18" y2="18" />
      </svg>
    </button>

    <!-- Chat panel -->
    <div
      id="cb-panel"
      class="cb-panel"
      :aria-hidden="!isOpen"
      role="dialog"
      aria-modal="true"
    >
      <div class="cb-panel__header">
        <h3 class="cb-panel__title">{{ labels.title }}</h3>
        <button
          class="cb-panel__close"
          :aria-label="labels.close"
          @click="close"
        >
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
               stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
               width="18" height="18">
            <line x1="18" y1="6" x2="6" y2="18" />
            <line x1="6" y1="6" x2="18" y2="18" />
          </svg>
        </button>
      </div>

      <!-- Messages area -->
      <div
        class="cb-panel__messages"
        id="cb-messages"
        role="log"
        aria-live="polite"
        ref="messagesContainer"
      >
        <div
          v-for="(msg, idx) in messages"
          :key="idx"
          :class="['cb-message', `cb-message--${msg.role}`, msg.extraClass]"
        >{{ msg.content }}</div>

        <!-- Loading indicator -->
        <div v-if="isLoading && !streamingContent" class="cb-message cb-message--loading">
          <span class="cb-typing-dot" />
          <span class="cb-typing-dot" />
          <span class="cb-typing-dot" />
        </div>

        <!-- Streaming message bubble -->
        <div
          v-if="streamingContent"
          class="cb-message cb-message--assistant cb-message--streaming"
        >{{ streamingContent }}</div>
      </div>

      <!-- Input area -->
      <div class="cb-panel__footer">
        <div class="cb-panel__input-row">
          <label for="cb-input" class="sr-only">{{ labels.placeholder }}</label>
          <textarea
            id="cb-input"
            ref="inputEl"
            v-model="inputText"
            class="cb-panel__input"
            :placeholder="labels.placeholder"
            :aria-label="labels.placeholder"
            :disabled="isLoading"
            rows="1"
            @keydown.enter.exact.prevent="send"
            @input="autoResize"
          />
          <button
            id="cb-send"
            class="cb-panel__send"
            :aria-label="labels.send"
            :disabled="isLoading || !inputText.trim()"
            @click="send"
          >
            <svg viewBox="0 0 24 24" fill="currentColor" width="20" height="20">
              <path d="M2.01 21L23 12 2.01 3 2 10l15 2-15 2z" />
            </svg>
          </button>
        </div>
        <div class="cb-panel__attribution">
          {{ labels.poweredBy }}
        </div>
      </div>

      <div class="sr-only" aria-live="assertive" id="cb-live-region">
        {{ liveRegionText }}
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { ref, computed, nextTick, watch, onMounted, onUnmounted } from 'vue'

// ── Props (mirrors TYPO3 JSON config — never the API key) ─────────────
interface Labels {
  title: string
  launcher?: string
  placeholder: string
  send: string
  close: string
  loading: string
  error: string
  errorEmpty: string
  errorNetwork: string
  errorDisabled: string
  poweredBy: string
}

interface Colors {
  primary: string
  background: string
  text: string
}

const props = withDefaults(defineProps<{
  endpoint: string
  model?: string
  startMessage?: string
  position?: 'bottom-right' | 'bottom-left'
  colors?: Colors
  labels?: Labels
}>(), {
  model: 'gpt-4o',
  startMessage: '',
  position: 'bottom-right',
  colors: () => ({ primary: '#4F9EF7', background: '#ffffff', text: '#1a1a1a' }),
  labels: () => ({
    title: 'Chat Assistant',
    launcher: 'Open chat',
    placeholder: 'Type your message…',
    send: 'Send',
    close: 'Close chat',
    loading: 'Thinking…',
    error: 'Something went wrong. Please try again.',
    errorEmpty: 'Please type a message.',
    errorNetwork: 'Network error. Check your connection.',
    errorDisabled: 'The chatbot is currently unavailable.',
    poweredBy: 'Powered by AI',
  }),
})

// ── State ──────────────────────────────────────────────────────────────
const isOpen = ref(false)
const isLoading = ref(false)
const inputText = ref('')
const messages = ref<Array<{ role: string; content: string; extraClass?: string }>>([])
const streamingContent = ref('')
const liveRegionText = ref('')
const messagesContainer = ref<HTMLElement | null>(null)
const inputEl = ref<HTMLTextAreaElement | null>(null)
let abortController: AbortController | null = null

// ── CSS variables (mirror --cb-* from classic Fluid widget) ────────────
const cssVars = computed(() => ({
  '--cb-primary': props.colors.primary,
  '--cb-bg': props.colors.background,
  '--cb-text': props.colors.text,
}))

// ── Visibility ─────────────────────────────────────────────────────────
// Controlled by parent: v-if on the component. This is here for internal state.
const visible = ref(true)

// ── Methods ────────────────────────────────────────────────────────────
function toggle() {
  isOpen.value ? close() : open()
}

function open() {
  isOpen.value = true
  if (messages.value.length === 0 && props.startMessage) {
    messages.value.push({ role: 'assistant', content: props.startMessage })
  }
  nextTick(() => {
    inputEl.value?.focus()
    scrollToBottom()
  })
}

function close() {
  isOpen.value = false
}

function scrollToBottom() {
  nextTick(() => {
    const el = messagesContainer.value
    if (el) el.scrollTop = el.scrollHeight
  })
}

function addMessage(role: string, content: string, extraClass?: string) {
  messages.value.push({ role, content, extraClass })
  liveRegionText.value = content
  scrollToBottom()
}

function autoResize() {
  nextTick(() => {
    const el = inputEl.value
    if (el) {
      el.style.height = 'auto'
      el.style.height = Math.min(el.scrollHeight, 120) + 'px'
    }
  })
}

async function send() {
  const text = inputText.value.trim()
  if (!text || isLoading.value) return

  inputText.value = ''
  autoResize()
  addMessage('user', text)
  isLoading.value = true

  try {
    abortController = new AbortController()

    const response = await fetch(props.endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        messages: messages.value.map(({ role, content }) => ({ role, content })),
        model: props.model,
        stream: true,
      }),
      signal: abortController.signal,
    })

    if (!response.ok) {
      let errorMsg = props.labels.error
      try {
        const err = await response.json()
        if (err.error) errorMsg = err.error
      } catch { /* use default */ }
      addMessage('system', errorMsg, 'cb-message--error')
      isLoading.value = false
      return
    }

    const contentType = response.headers.get('content-type') || ''
    if (!contentType.includes('text/event-stream')) {
      // Non-streaming response
      const data = await response.json()
      const reply = data.content || data.message || 'No response.'
      addMessage('assistant', reply)
      isLoading.value = false
      return
    }

    // SSE streaming
    streamingContent.value = ''
    const reader = response.body!.getReader()
    const decoder = new TextDecoder()
    let buffer = ''

    while (true) {
      const { done, value } = await reader.read()
      if (done) break

      buffer += decoder.decode(value, { stream: true })
      const lines = buffer.split('\n')
      buffer = lines.pop() || ''

      for (const line of lines) {
        if (!line.startsWith('data: ')) continue
        const payload = line.slice(6).trim()

        if (payload === '[DONE]') {
          isLoading.value = false
          if (streamingContent.value) {
            addMessage('assistant', streamingContent.value)
          }
          streamingContent.value = ''
          return
        }

        try {
          const parsed = JSON.parse(payload)
          if (parsed.error) {
            addMessage('system',
              typeof parsed.error === 'string' ? parsed.error : props.labels.error,
              'cb-message--error')
            isLoading.value = false
            streamingContent.value = ''
            return
          }
          const delta = parsed.choices?.[0]?.delta?.content
            ?? parsed.choices?.[0]?.message?.content
            ?? ''
          if (delta) {
            streamingContent.value += delta
            scrollToBottom()
          }
        } catch { /* non-JSON line */ }
      }
    }

    isLoading.value = false
    if (streamingContent.value) {
      addMessage('assistant', streamingContent.value)
    }
    streamingContent.value = ''
  } catch (err: any) {
    if (err.name === 'AbortError') {
      isLoading.value = false
      streamingContent.value = ''
      return
    }
    addMessage('system', props.labels.errorNetwork, 'cb-message--error')
    isLoading.value = false
    streamingContent.value = ''
  }
}

// ── Keyboard: Escape to close ──────────────────────────────────────────
function onKeydown(e: KeyboardEvent) {
  if (e.key === 'Escape' && isOpen.value) {
    if (isLoading.value && abortController) {
      abortController.abort()
    }
    close()
  }
}

onMounted(() => document.addEventListener('keydown', onKeydown))
onUnmounted(() => document.removeEventListener('keydown', onKeydown))
</script>

<style scoped>
/* Reuse chatbot.css from the extension as a starting point.
   Add scoped here, or import globally. The --cb-* CSS variables are
   defined inline via :style on the root .cb-widget div. */

.sr-only {
  position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px;
  overflow: hidden; clip: rect(0,0,0,0); white-space: nowrap; border: 0;
}

.cb-widget {
  position: fixed; z-index: 9999;
  font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, sans-serif;
  font-size: 14px; line-height: 1.5;
}
.cb-widget--bottom-right { bottom: 20px; right: 20px; }
.cb-widget--bottom-left  { bottom: 20px; left: 20px; }

.cb-launcher {
  width: 56px; height: 56px; border-radius: 50%; border: none;
  background: var(--cb-primary, #4F9EF7); color: #fff; cursor: pointer;
  display: flex; align-items: center; justify-content: center;
  box-shadow: 0 4px 12px rgba(0,0,0,.2);
  transition: transform .2s, box-shadow .2s;
  position: relative; z-index: 10000;
}
.cb-launcher:hover { transform: scale(1.08); box-shadow: 0 6px 16px rgba(0,0,0,.28); }
.cb-launcher:focus-visible { outline: 3px solid var(--cb-primary, #4F9EF7); outline-offset: 2px; }
.cb-launcher__icon { width: 24px; height: 24px; }

.cb-panel {
  position: absolute; bottom: 68px; width: 380px; max-height: 600px;
  background: var(--cb-bg, #fff); color: var(--cb-text, #1a1a1a);
  border-radius: 12px; box-shadow: 0 8px 32px rgba(0,0,0,.18);
  flex-direction: column; overflow: hidden;
  border: 1px solid rgba(0,0,0,.08);
  display: none;
}
.cb-widget--bottom-right .cb-panel { right: 0; }
.cb-widget--bottom-left  .cb-panel { left: 0; }
.cb-widget--open .cb-panel { display: flex; }

.cb-panel__header {
  display: flex; align-items: center; justify-content: space-between;
  padding: 14px 16px; background: var(--cb-primary, #4F9EF7); color: #fff;
  flex-shrink: 0;
}
.cb-panel__title { margin: 0; font-size: 15px; font-weight: 600; }
.cb-panel__close {
  background: none; border: none; color: #fff; cursor: pointer;
  padding: 4px; border-radius: 4px; display: flex; align-items: center; justify-content: center;
}
.cb-panel__close:hover { background: rgba(255,255,255,.2); }
.cb-panel__close:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }

.cb-panel__messages {
  flex: 1; overflow-y: auto; padding: 16px;
  display: flex; flex-direction: column; gap: 12px;
  min-height: 100px; max-height: 380px;
}

.cb-message {
  max-width: 85%; padding: 10px 14px; border-radius: 12px;
  font-size: 13.5px; line-height: 1.55; word-wrap: break-word; white-space: pre-wrap;
}
.cb-message--assistant { align-self: flex-start; background: rgba(0,0,0,.06); border-bottom-left-radius: 4px; }
.cb-message--user { align-self: flex-end; background: var(--cb-primary, #4F9EF7); color: #fff; border-bottom-right-radius: 4px; }
.cb-message--system { align-self: center; font-size: 12px; color: var(--cb-text, #1a1a1a); opacity: .7; max-width: 90%; text-align: center; padding: 6px 12px; }
.cb-message--error { align-self: center; background: #FEE2E2; color: #991B1B; border-radius: 8px; font-size: 12.5px; padding: 8px 14px; }

.cb-message--loading {
  align-self: flex-start; background: rgba(0,0,0,.06);
  border-bottom-left-radius: 4px; display: flex; gap: 4px; padding: 14px 18px;
}
.cb-typing-dot {
  width: 7px; height: 7px; border-radius: 50%;
  background: var(--cb-text, #1a1a1a); opacity: .4;
  animation: cb-bounce 1.4s infinite ease-in-out both;
}
.cb-typing-dot:nth-child(1) { animation-delay: -.32s; }
.cb-typing-dot:nth-child(2) { animation-delay: -.16s; }

@keyframes cb-bounce {
  0%, 80%, 100% { transform: scale(.6); opacity: .3; }
  40% { transform: scale(1); opacity: .7; }
}

.cb-panel__footer {
  border-top: 1px solid rgba(0,0,0,.08); padding: 10px 14px;
  flex-shrink: 0; background: var(--cb-bg, #fff);
}
.cb-panel__input-row { display: flex; align-items: flex-end; gap: 6px; }
.cb-panel__input {
  flex: 1; border: 1px solid rgba(0,0,0,.15); border-radius: 8px;
  padding: 8px 12px; font-size: 13.5px; font-family: inherit;
  resize: none; outline: none;
  background: var(--cb-bg, #fff); color: var(--cb-text, #1a1a1a);
  max-height: 120px; min-height: 20px; line-height: 1.5;
}
.cb-panel__input:focus { border-color: var(--cb-primary, #4F9EF7); box-shadow: 0 0 0 3px rgba(79,158,247,.2); }
.cb-panel__input:disabled { opacity: .5; cursor: not-allowed; }

.cb-panel__send {
  flex-shrink: 0; width: 38px; height: 38px; border-radius: 50%; border: none;
  background: var(--cb-primary, #4F9EF7); color: #fff; cursor: pointer;
  display: flex; align-items: center; justify-content: center;
  transition: opacity .15s, transform .15s;
}
.cb-panel__send:hover { opacity: .9; transform: scale(1.05); }
.cb-panel__send:disabled { opacity: .4; cursor: not-allowed; transform: none; }
.cb-panel__send:focus-visible { outline: 3px solid var(--cb-primary, #4F9EF7); outline-offset: 2px; }

.cb-panel__attribution { text-align: center; font-size: 11px; color: var(--cb-text, #1a1a1a); opacity: .5; padding-top: 6px; }

@media (max-width: 480px) {
  .cb-panel { width: calc(100vw - 32px); max-height: calc(100vh - 120px); }
  .cb-widget--bottom-right, .cb-widget--bottom-left { bottom: 12px; right: 12px; left: auto; }
  .cb-panel { bottom: 64px; right: 0; }
  .cb-panel__messages { max-height: calc(100vh - 300px); }
}
</style>
