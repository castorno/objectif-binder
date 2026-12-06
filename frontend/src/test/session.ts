import { http, HttpResponse } from 'msw'
import type { User } from '../api/types'
import { demoPassword, demoUser } from './fixtures'
import { server } from './server'

const ACCESS_TOKEN = 'test-access-token'

/**
 * Makes the API behave as for a browser holding a valid session: the refresh
 * cookie yields an access token, and that token identifies `user`. Mount the
 * application afterwards and it restores the session by itself, as it does
 * on a page reload.
 */
export function signInAs(user: User = demoUser) {
  server.use(
    http.post('*/api/auth/refresh', () => HttpResponse.json({ token: ACCESS_TOKEN })),
    http.get('*/api/me', ({ request }) =>
      request.headers.get('Authorization') === `Bearer ${ACCESS_TOKEN}`
        ? HttpResponse.json(user)
        : HttpResponse.json({ error: 'Authentication required.' }, { status: 401 }),
    ),
  )

  return user
}

/**
 * Makes the API accept the credentials of `user` on the login route, and
 * recognise them afterwards. Returns the bodies the login route received.
 */
export function allowLogin(user: User = demoUser, password: string = demoPassword) {
  const attempts: unknown[] = []
  let signedIn = false

  server.use(
    http.post('*/api/auth/login', async ({ request }) => {
      const body = (await request.json()) as { email?: unknown; password?: unknown }
      attempts.push(body)

      if (body.email !== user.email || body.password !== password) {
        return HttpResponse.json({ error: 'Invalid credentials.' }, { status: 401 })
      }
      signedIn = true

      return HttpResponse.json({ token: ACCESS_TOKEN })
    }),
    http.get('*/api/me', ({ request }) =>
      signedIn && request.headers.get('Authorization') === `Bearer ${ACCESS_TOKEN}`
        ? HttpResponse.json(user)
        : HttpResponse.json({ error: 'Authentication required.' }, { status: 401 }),
    ),
  )

  return attempts
}

/**
 * Makes the API behave as a closed instance, where nobody may sign up.
 * Returns whether the application has asked yet.
 */
export function closeRegistration() {
  let asked = false
  server.use(
    http.get('*/api/auth/registration', () => {
      asked = true

      return HttpResponse.json({ enabled: false })
    }),
  )

  return () => asked
}

/**
 * Makes the API accept a new account on the registration route, then accept
 * its credentials on the login route. Returns the bodies each route received.
 */
export function allowRegistration() {
  const registrations: unknown[] = []
  const logins: unknown[] = []
  let account: { user: User; password: unknown } | null = null
  let signedIn = false

  server.use(
    http.post('*/api/auth/register', async ({ request }) => {
      const body = (await request.json()) as { email: string; password: unknown }
      registrations.push(body)
      account = { user: { id: 'user-new', email: body.email, isAdmin: false, defaultCondition: null }, password: body.password }

      return HttpResponse.json(account.user, { status: 201 })
    }),
    http.post('*/api/auth/login', async ({ request }) => {
      const body = (await request.json()) as { email?: unknown; password?: unknown }
      logins.push(body)

      if (account === null || body.email !== account.user.email || body.password !== account.password) {
        return HttpResponse.json({ error: 'Invalid credentials.' }, { status: 401 })
      }
      signedIn = true

      return HttpResponse.json({ token: ACCESS_TOKEN })
    }),
    http.get('*/api/me', ({ request }) =>
      signedIn && account !== null && request.headers.get('Authorization') === `Bearer ${ACCESS_TOKEN}`
        ? HttpResponse.json(account.user)
        : HttpResponse.json({ error: 'Authentication required.' }, { status: 401 }),
    ),
  )

  return { registrations, logins }
}
