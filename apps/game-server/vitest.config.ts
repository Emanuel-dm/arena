import { defineConfig } from 'vitest/config'

export default defineConfig({
  test: {
    include: ['tests/**/*.test.ts'],
    environment: 'node',
    globals: true,
    server: {
      deps: {
        // Colyseus 0.16 tiene imports ESM sin extension; force vitest a resolverlos
        // atraves de la cadena CJS en lugar de intentar la ESM rota.
        inline: [/^@colyseus\//, 'colyseus'],
      },
    },
  },
})
