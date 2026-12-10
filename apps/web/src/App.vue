<script setup lang="ts">
import { RouterView } from 'vue-router'
</script>

<template>
  <main class="shell">
    <h1>THE ARENA</h1>
    <p>Phase 00 scaffold. Business modules not implemented yet.</p>
    <RouterView />
  </main>
</template>

<style>
:root {
  color-scheme: dark;
}
body {
  margin: 0;
  font-family: system-ui, sans-serif;
  background: #0f1115;
  color: #e6e9ef;
}
.shell {
  max-width: 720px;
  margin: 4rem auto;
  padding: 0 1rem;
}
</style>
