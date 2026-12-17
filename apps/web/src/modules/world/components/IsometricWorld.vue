<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import Phaser from 'phaser'
import type { ChatSendMessage, WorldMap } from '@arena/game-protocol'
import { LobbyScene } from '@/game/LobbyScene'
import { RealtimeClient } from '@/modules/world/services/realtime'
import { useChatStore } from '@/modules/world/stores/useChatStore'
import ChatPanel from '@/modules/world/components/ChatPanel.vue'

/**
 * Montaje de Phaser dentro de Vue. El wrapper es responsable de:
 *  - Conseguir map + token + wsUrl (props).
 *  - Instanciar RealtimeClient, conectarse a /lobby.
 *  - Boot de Phaser con la LobbyScene inyectando room + sendMove.
 *  - Teardown limpio en unmount.
 */

const props = defineProps<{
  wsUrl: string
  token: string
  map: WorldMap
  width?: number
  height?: number
}>()

const canvasHost = ref<HTMLDivElement | null>(null)
let phaserGame: Phaser.Game | null = null
let realtime: RealtimeClient | null = null
const connectionError = ref<string | null>(null)
const chat = useChatStore()

function sendChat(msg: ChatSendMessage): void {
  realtime?.sendChat(msg)
}

onMounted(async () => {
  realtime = new RealtimeClient({ wsUrl: props.wsUrl, token: props.token })
  try {
    const room = await realtime.joinLobby()

    realtime.onChatMessage((m) => chat.append(m))
    realtime.onChatRejected((r) => chat.rejection(r))

    phaserGame = new Phaser.Game({
      type: Phaser.AUTO,
      parent: canvasHost.value ?? undefined,
      width: props.width ?? 960,
      height: props.height ?? 540,
      backgroundColor: '#0f1115',
      scene: [LobbyScene],
      banner: false,
    })

    phaserGame.scene.start('LobbyScene', {
      map: props.map,
      room,
      sendMove: (d: { x: number; y: number }) => realtime!.sendMove(d),
    })
  } catch (err) {
    connectionError.value = err instanceof Error ? err.message : 'connection failed'
  }
})

onBeforeUnmount(async () => {
  phaserGame?.destroy(true)
  phaserGame = null
  await realtime?.leave()
  realtime = null
})
</script>

<template>
  <div class="world-wrapper">
    <div ref="canvasHost" class="world-canvas" />
    <p v-if="connectionError" class="world-error">Connection error: {{ connectionError }}</p>
    <ChatPanel :send="sendChat" />
  </div>
</template>

<style scoped>
.world-wrapper {
  width: 100%;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.5rem;
}
.world-canvas {
  border: 1px solid #3a3a3a;
  border-radius: 4px;
}
.world-error {
  color: #ff6b6b;
  font-family: monospace;
}
</style>
