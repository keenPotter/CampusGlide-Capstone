import { defineStore } from 'pinia'
import api, { TOKEN_KEY, unwrap } from '@/lib/api'

export const useAuthStore = defineStore('auth', {
  state: () => ({
    user: null,
    token: sessionStorage.getItem(TOKEN_KEY),
    ready: false,
  }),

  getters: {
    isAuthenticated: (state) => Boolean(state.token && state.user),
    role: (state) => state.user?.role ?? null,
    isSuperAdmin: (state) => state.user?.role === 'super_admin',
    isAdministrator: (state) => state.user?.role === 'administrator',
    isAdmin: (state) => ['super_admin', 'administrator'].includes(state.user?.role),
    canApproveRequests: (state) => ['super_admin', 'administrator'].includes(state.user?.role),
    isAdministratorOrStaff: (state) => ['super_admin', 'administrator', 'staff'].includes(state.user?.role),
    // Reassigning trips and deciding Date Change Requests: Admins and Staff.
    canManageTrips: (state) => ['super_admin', 'administrator', 'staff'].includes(state.user?.role),
    isFaculty: (state) => state.user?.role === 'faculty',
    isStaff: (state) => state.user?.role === 'staff',
    isDriver: (state) => state.user?.role === 'driver',
  },

  actions: {
    setToken(token) {
      this.token = token
      if (token) {
        sessionStorage.setItem(TOKEN_KEY, token)
      } else {
        sessionStorage.removeItem(TOKEN_KEY)
      }
    },

    async login(credentials) {
      const { data } = await api.post('/login', credentials)
      this.setToken(data.token)
      this.user = data.user
      this.ready = true
      return this.user
    },

    async fetchUser() {
      if (!this.token) {
        this.ready = true
        return null
      }

      try {
        const response = await api.get('/user')
        this.user = unwrap(response)
      } catch {
        this.setToken(null)
        this.user = null
      } finally {
        this.ready = true
      }

      return this.user
    },

    async logout() {
      try {
        await api.post('/logout', null, { skipAuthRedirect: true })
      } catch {
        // token may already be invalid — clear locally regardless
      }
      this.setToken(null)
      this.user = null
    },
  },
})