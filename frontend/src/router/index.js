import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

const routes = [
  { path: '/', redirect: { name: 'dashboard' } },
  {
    path: '/login',
    name: 'login',
    component: () => import('@/views/LoginFormView.vue'),
    meta: { guestOnly: true },
  },
  {
    path: '/login/sign-in',
    name: 'login.form',
    redirect: (to) => ({ name: 'login', query: to.query }),
  },
  {
    path: '/dashboard',
    name: 'dashboard',
    component: () => import('@/views/DashboardView.vue'),
    meta: { requiresAuth: true },
  },
  {
    path: '/requests',
    name: 'requests.index',
    component: () => import('@/views/requests/RequestListView.vue'),
    meta: { requiresAuth: true, roles: ['super_admin', 'administrator', 'faculty'] },
  },
  {
    path: '/requests/new',
    name: 'requests.create',
    redirect: { name: 'requests.index', query: { create: '1' } },
    meta: { requiresAuth: true, roles: ['faculty'] },
  },
  {
    path: '/requests/:id',
    name: 'requests.show',
    component: () => import('@/views/requests/RequestDetailView.vue'),
    meta: { requiresAuth: true, roles: ['super_admin', 'administrator', 'faculty'] },
  },
  {
    path: '/requests/:id/edit',
    name: 'requests.edit',
    component: () => import('@/views/requests/RequestFormView.vue'),
    meta: { requiresAuth: true, roles: ['faculty'] },
  },
  // Administrators and staff manage allocations here.
  {
    path: '/allocations',
    name: 'allocations',
    component: () => import('@/views/allocations/AllocationsView.vue'),
    meta: { requiresAuth: true, roles: ['super_admin', 'administrator', 'staff'] },
  },
  {
    path: '/trip-modification-requests',
    alias: '/date-change-requests',
    name: 'tripModificationRequests',
    component: () => import('@/views/allocations/DateChangeRequestsView.vue'),
    meta: { requiresAuth: true, roles: ['super_admin', 'administrator', 'staff', 'faculty'] },
  },
  {
    path: '/trip-schedule',
    name: 'tripSchedule',
    component: () => import('@/views/trip-schedule/TripScheduleView.vue'),
    meta: { requiresAuth: true, roles: ['super_admin', 'administrator', 'staff'] },
  },
  {
    path: '/reports',
    name: 'reports',
    component: () => import('@/views/reports/TripReportView.vue'),
    meta: { requiresAuth: true, roles: ['super_admin', 'administrator'] },
  },
  {
    path: '/shared',
    name: 'sharedWithMe',
    component: () => import('@/views/shared/SharedWithMeView.vue'),
    meta: { requiresAuth: true, roles: ['super_admin', 'administrator'] },
  },
  {
    path: '/my-trips',
    alias: '/my-trip-schedule',
    name: 'myTrips',
    component: () => import('@/views/trip-schedule/FacultyTripScheduleView.vue'),
    meta: { requiresAuth: true, roles: ['faculty', 'driver'] },
  },
  {
    path: '/my-trip-calendar',
    name: 'driverTripCalendar',
    component: () => import('@/views/trip-schedule/DriverTripCalendarView.vue'),
    meta: { requiresAuth: true, roles: ['driver'] },
  },
  {
    path: '/maintenance',
    name: 'maintenance',
    component: () => import('@/views/maintenance/MaintenanceView.vue'),
    meta: { requiresAuth: true, roles: ['super_admin', 'administrator'] },
  },
  {
    path: '/audit-logs',
    name: 'auditLogs',
    component: () => import('@/views/AuditLogsView.vue'),
    meta: { requiresAuth: true, roles: ['super_admin'], showForbidden: true },
  },
  {
    path: '/system-backups',
    name: 'systemBackups',
    component: () => import('@/views/SystemBackupsView.vue'),
    meta: { requiresAuth: true, roles: ['super_admin'], showForbidden: true },
  },
  {
    path: '/forbidden',
    name: 'forbidden',
    component: () => import('@/views/ForbiddenView.vue'),
    meta: { requiresAuth: true },
  },
  {
    path: '/users',
    name: 'users.index',
    component: () => import('@/views/users/UsersView.vue'),
    meta: { requiresAuth: true, roles: ['super_admin'] },
  },
  {
    path: '/users/new',
    redirect: { name: 'users.index' },
    meta: { requiresAuth: true, roles: ['super_admin'] },
  },
  {
    path: '/:pathMatch(.*)*',
    name: 'notFound',
    component: () => import('@/views/NotFoundView.vue'),
  },
]

const router = createRouter({
  history: createWebHistory(),
  routes,
  scrollBehavior: () => ({ top: 0 }),
})

router.beforeEach(async (to) => {
  const auth = useAuthStore()

  if (!auth.ready) {
    await auth.fetchUser()
  }

  if (to.meta.requiresAuth && !auth.isAuthenticated) {
    return { name: 'login', query: { redirect: to.fullPath } }
  }

  if (to.meta.guestOnly && auth.isAuthenticated) {
    return { name: 'dashboard' }
  }

  // Wrong role (for example, faculty typing /users/new): send back to the dashboard.
  if (to.meta.roles && !to.meta.roles.includes(auth.role)) {
    if (to.meta.showForbidden) {
      return { name: 'forbidden' }
    }

    return { name: 'dashboard' }
  }

  return true
})

export default router