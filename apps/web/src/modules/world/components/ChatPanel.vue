<script setup lang="ts">
import { ref } from 'vue'
import { storeToRefs } from 'pinia'
import type { ChatSendMessage } from '@arena/game-protocol'
import { useChatStore } from '@/modules/world/stores/useChatStore'

/**
 * ChatPanel — UX minimo del chat del lobby.
 *
 * SW-04.1 §C.1: safe rendering — todo el body se trata como texto, nunca
 * como HTML. No se usa v-html en ninguna parte.
 *
 * El componente es presentational: recibe la funcion `send` y suscribe
 * los mensajes al store. El wiring con Colyseus lo hace IsometricWorld /
 * LobbyPage.
 */

// eslint-disable-next-line no-unused-vars
type SendFn = (msg: ChatSendMessage) => void
const props = defineProps<{
  send: SendFn
}>()

const store = useChatStore()
const { messages, lastRejection } = storeToRefs(store)

const draft = ref('')

function submit(): void {
  const body = draft.value.trim()
  if (body.length === 0) return
  if (body.length > 500) return
  props.send({ type: 'chat.send', scope: 'lobby', body })
  draft.value = ''
}

function formatTime(ms: number): string {
  // ISO UTC con sufijo Z — el navegador decide si mostrar local.
  const d = new Date(ms)
  return d.toLocaleTimeString()
}
</script>

<template>
  <section class="chat-panel">
    <h3>Chat del lobby</h3>
    <ul class="chat-messages">
      <li v-for="m in messages" :key="m.id" class="chat-line">
        <time class="chat-time">{{ formatTime(m.sentAtMs) }}</time>
        <span class="chat-user">{{ m.senderUsername }}</span>
        <!-- v-text crea text node: cero riesgo XSS por body. -->
        <span v-text="m.body" class="chat-body" />
      </li>
    </ul>
    <p v-if="lastRejection" class="chat-error">
      No se envió: <span v-text="lastRejection.reason" />
    </p>
    <form @submit.prevent="submit" class="chat-input">
      <input
        v-model="draft"
        maxlength="500"
        placeholder="Mensaje al lobby…"
        aria-label="Mensaje al lobby"
      />
      <button type="submit" :disabled="draft.trim().length === 0">Enviar</button>
    </form>
  </section>
</template>

<style scoped>
.chat-panel {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding: 0.5rem;
  background: #171a21;
  border: 1px solid #2a2a2a;
  border-radius: 4px;
  width: 100%;
  max-width: 480px;
}
.chat-messages {
  list-style: none;
  margin: 0;
  padding: 0;
  max-height: 240px;
  overflow-y: auto;
  font-family: monospace;
  font-size: 13px;
}
.chat-line {
  display: grid;
  grid-template-columns: auto auto 1fr;
  gap: 6px;
  padding: 2px 0;
  line-height: 1.3;
}
.chat-time {
  color: #666;
}
.chat-user {
  color: #4a9eff;
}
.chat-body {
  color: #e6e9ef;
  white-space: pre-wrap;
  word-break: break-word;
}
.chat-error {
  color: #ff6b6b;
  font-family: monospace;
  font-size: 12px;
}
.chat-input {
  display: flex;
  gap: 4px;
}
.chat-input input {
  flex: 1;
  background: #0f1115;
  color: #e6e9ef;
  border: 1px solid #333;
  border-radius: 2px;
  padding: 4px 8px;
}
.chat-input button {
  background: #4a9eff;
  color: #fff;
  border: 0;
  border-radius: 2px;
  padding: 4px 12px;
  cursor: pointer;
}
.chat-input button:disabled {
  background: #2a2a2a;
  cursor: not-allowed;
}
</style>
