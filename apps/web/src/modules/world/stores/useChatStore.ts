import { defineStore } from 'pinia'
import { ref } from 'vue'
import type { ChatMessageDelivered, ChatRejected } from '@arena/game-protocol'

/**
 * Store de mensajes de chat en memoria. v1 solo retiene los ultimos N.
 * Nunca almacena HTML ni usa v-html al renderizar: ChatPanel usa v-text/{{}}
 * siempre (SW-04.1 §C.1).
 */
export const useChatStore = defineStore('chat', () => {
  const MAX_LINES = 200

  const messages = ref<ChatMessageDelivered[]>([])
  const lastRejection = ref<ChatRejected | null>(null)

  function append(msg: ChatMessageDelivered): void {
    messages.value.push(msg)
    if (messages.value.length > MAX_LINES) {
      messages.value.splice(0, messages.value.length - MAX_LINES)
    }
  }

  function rejection(r: ChatRejected): void {
    lastRejection.value = r
  }

  function clearRejection(): void {
    lastRejection.value = null
  }

  return { messages, lastRejection, append, rejection, clearRejection }
})
