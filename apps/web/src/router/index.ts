import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'

const routes: RouteRecordRaw[] = [
  { path: '/', name: 'home', component: () => import('@/views/HomeView.vue') },
  {
    path: '/lobby',
    name: 'lobby',
    component: () => import('@/modules/world/pages/LobbyPage.vue'),
    props: () => ({
      accessToken: window.localStorage.getItem('arena.access_token') ?? '',
    }),
  },
]

export const router = createRouter({
  history: createWebHistory(),
  routes,
})
