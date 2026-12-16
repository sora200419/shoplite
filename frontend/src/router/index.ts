import { createRouter, createWebHistory } from 'vue-router'
import HomeView from '../views/HomeView.vue'
import { useAuthStore } from '@/stores/auth'

declare module 'vue-router' {
  interface RouteMeta {
    /** Only for logged-in users; others go to the login page first. */
    requiresAuth?: boolean
    /** Only for logged-out users (login, register); logged-in users go home. */
    guestOnly?: boolean
  }
}

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    { path: '/', name: 'home', component: HomeView },
    {
      path: '/login',
      name: 'login',
      component: () => import('../views/LoginView.vue'),
      meta: { guestOnly: true },
    },
    {
      path: '/register',
      name: 'register',
      component: () => import('../views/RegisterView.vue'),
      meta: { guestOnly: true },
    },
    {
      path: '/account',
      name: 'account',
      component: () => import('../views/AccountView.vue'),
      meta: { requiresAuth: true },
    },
  ],
})

// These checks only shape the UI. The API enforces every rule itself.
router.beforeEach(async (to) => {
  const auth = useAuthStore()
  // Check once, and again on each navigation while the last check failed (API down), so a
  // user who still has a valid session is recognised as soon as the API is back.
  if (!auth.loaded || auth.loadError) await auth.fetchUser()

  if (to.meta.requiresAuth && !auth.isLoggedIn) {
    return { name: 'login', query: { redirect: to.fullPath } }
  }
  if (to.meta.guestOnly && auth.isLoggedIn) return { name: 'home' }
  return true
})

export default router
