import { createRouter, createWebHistory } from 'vue-router'
import ProductListView from '../views/ProductListView.vue'
import { setPageTitle } from '@/lib/pageTitle'
import { useAuthStore } from '@/stores/auth'

declare module 'vue-router' {
  interface RouteMeta {
    /** The browser tab's title, until the page sets a better one (usePageTitle). */
    title: string
    /** Only for logged-in users; others go to the login page first. */
    requiresAuth?: boolean
    /** Only for admins; logged-in customers go home. Use with requiresAuth. */
    requiresAdmin?: boolean
    /** Only for logged-out users (login, register); logged-in users go home. */
    guestOnly?: boolean
  }
}

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    { path: '/', name: 'home', component: ProductListView, meta: { title: 'Products' } },
    {
      path: '/products/:id(\\d+)',
      name: 'product',
      component: () => import('../views/ProductDetailView.vue'),
      meta: { title: 'Product' },
    },
    {
      path: '/admin/products',
      name: 'admin-products',
      component: () => import('../views/AdminProductsView.vue'),
      meta: { title: 'Manage products', requiresAuth: true, requiresAdmin: true },
    },
    {
      path: '/cart',
      name: 'cart',
      component: () => import('../views/CartView.vue'),
      meta: { title: 'Your cart', requiresAuth: true },
    },
    {
      path: '/orders',
      name: 'orders',
      component: () => import('../views/OrdersView.vue'),
      meta: { title: 'My orders', requiresAuth: true },
    },
    {
      path: '/orders/:id(\\d+)',
      name: 'order',
      component: () => import('../views/OrderDetailView.vue'),
      meta: { title: 'Order', requiresAuth: true },
    },
    {
      path: '/login',
      name: 'login',
      component: () => import('../views/LoginView.vue'),
      meta: { title: 'Log in', guestOnly: true },
    },
    {
      path: '/register',
      name: 'register',
      component: () => import('../views/RegisterView.vue'),
      meta: { title: 'Register', guestOnly: true },
    },
    {
      path: '/account',
      name: 'account',
      component: () => import('../views/AccountView.vue'),
      meta: { title: 'My account', requiresAuth: true },
    },
    {
      path: '/:pathMatch(.*)*',
      name: 'not-found',
      component: () => import('../views/NotFoundView.vue'),
      meta: { title: 'Page not found' },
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
  if (to.meta.requiresAdmin && !auth.isAdmin) return { name: 'home' }
  if (to.meta.guestOnly && auth.isLoggedIn) return { name: 'home' }
  return true
})

router.afterEach((to, from, failure) => {
  // Only for a new page: a new ?page= or search keeps the title the page has set itself.
  if (!failure && (to.path !== from.path || to.name !== from.name)) setPageTitle(to.meta.title)
})

export default router
