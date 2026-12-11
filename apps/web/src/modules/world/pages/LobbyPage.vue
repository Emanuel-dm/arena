<script setup lang="ts">
import { ref, onMounted } from 'vue'
import type { WorldMap } from '@arena/game-protocol'
import IsometricWorld from '@/modules/world/components/IsometricWorld.vue'

/**
 * Pagina del lobby. Pide al API un discovery (ws_url) + la definicion del mapa
 * y entrega al componente IsometricWorld el token JWT que ya vive en storage
 * (proveniente del Identity Core).
 */

const props = defineProps<{
  apiBase?: string
  accessToken: string
}>()

const map = ref<WorldMap | null>(null)
const wsUrl = ref<string | null>(null)
const error = ref<string | null>(null)

onMounted(async () => {
  try {
    const apiBase = props.apiBase ?? '/api/v1'
    const discovery = await fetch(`${apiBase}/ws/lobby/ticket`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Authorization: `Bearer ${props.accessToken}`,
      },
    })
    if (!discovery.ok) throw new Error(`discovery ${discovery.status}`)
    const payload = (await discovery.json()) as { ws_url: string }
    wsUrl.value = payload.ws_url

    // Mapa embebido por simplicidad en v1; en futuro vendria de /api/v1/world/maps/:name
    const res = await fetch('/maps/lobby-v1.json')
    if (!res.ok) throw new Error('map load failed')
    map.value = (await res.json()) as WorldMap
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'load failed'
  }
})
</script>

<template>
  <section class="lobby-page">
    <h2>Arena Lobby</h2>
    <p v-if="error" class="lobby-error">{{ error }}</p>
    <IsometricWorld
      v-if="map && wsUrl"
      :ws-url="wsUrl"
      :token="accessToken"
      :map="map"
      :width="1024"
      :height="540"
    />
  </section>
</template>

<style scoped>
.lobby-page {
  padding: 1rem;
}
.lobby-error {
  color: #ff6b6b;
  font-family: monospace;
}
</style>
