import { createRouter, createWebHistory, createWebHashHistory } from 'vue-router'
import { tracker } from '@/utils/tracker'

const routes = [
  {
    path: '/',
    name: 'Home',
    redirect: '/files'
  },
  {
    path: '/landing',
    name: 'Landing',
    component: () => import('@/views/HomePage.vue')
  },
  {
    path: '/connect',
    name: 'Connect',
    component: () => import('@/views/ConnectPage.vue')
  },
  {
    path: '/files',
    name: 'Files',
    component: () => import('@/views/FilesPage.vue')
  },
  {
    path: '/history',
    name: 'History',
    component: () => import('@/views/HistoryPage.vue')
  },
  {
    path: '/settings',
    name: 'Settings',
    component: () => import('@/views/SettingsPage.vue')
  },
  {
    path: '/log',
    name: 'Log',
    component: () => import('@/views/LogPage.vue')
  },
  {
    path: '/favorites',
    name: 'Favorites',
    component: () => import('@/views/FavoritesPage.vue')
  },
  {
    path: '/faq',
    name: 'FAQ',
    component: () => import('@/views/FAQPage.vue')
  },
  {
    path: '/contact',
    name: 'Contact',
    component: () => import('@/views/ContactPage.vue')
  },
  {
    path: '/docs',
    name: 'Docs',
    component: () => import('@/views/DocsPage.vue')
  },
  {
    path: '/privacy',
    name: 'Privacy',
    component: () => import('@/views/PrivacyPage.vue')
  },
  {
    path: '/terms',
    name: 'Terms',
    component: () => import('@/views/TermsPage.vue')
  },
  {
    path: '/guest/:token',
    name: 'Guest',
    component: () => import('@/views/GuestPage.vue')
  },
  {
    path: '/dashboard',
    name: 'Dashboard',
    component: () => import('@/views/DashboardPage.vue')
  },
  {
    path: '/terminal',
    name: 'Terminal',
    component: () => import('@/views/TerminalPage.vue')
  },
  {
    path: '/permissions',
    name: 'Permissions',
    component: () => import('@/views/PermissionsPage.vue')
  },
  {
    path: '/gallery',
    name: 'Gallery',
    component: () => import('@/views/GalleryPage.vue')
  },
  {
    path: '/monitoring',
    name: 'Monitoring',
    component: () => import('@/views/MonitoringPage.vue')
  },
  {
    path: '/sync',
    name: 'Sync',
    component: () => import('@/views/SyncPage.vue')
  },
  {
    path: '/admin',
    name: 'AdminAnalytics',
    component: () => import('@/views/AdminAnalyticsPage.vue')
  }
]

// Détection de l'environnement (Electron desktop vs Web)
const isElectron = window?.electronAPI?.isElectron === true ||
  navigator.userAgent.toLowerCase().includes('electron')

const router = createRouter({
  history: isElectron ? createWebHashHistory() : createWebHistory(),
  routes,
  scrollBehavior() {
    return { top: 0, behavior: 'smooth' }
  }
})

// Gestion du mode autonome PWA
const isPWA = () => window.matchMedia('(display-mode: standalone)').matches ||
  window.navigator.standalone === true

let pwaRedirectDone = false
router.beforeEach((to) => {
  // Redirection directe vers les fichiers ou la connexion en mode PWA
  if (!pwaRedirectDone && to.name === 'Home' && isPWA()) {
    pwaRedirectDone = true
    import('@/stores/connection').then(({ useConnectionStore }) => {
      const store = useConnectionStore()
      if (store.isConnected) {
        router.replace('/files')
      } else {
        router.replace('/connect')
      }
    })
    return false
  }
})

// Mise à jour dynamique du titre du document
router.afterEach((to) => {
  const baseTitle = 'NexusFTP - Client FTP & SFTP Premium En Ligne'
  if (to.name && to.name !== 'Home') {
    document.title = `${to.name.toString()} | ${baseTitle}`
  } else {
    document.title = baseTitle
  }
})

// Suivi d'audience et navigation
tracker.init(router)

export default router
