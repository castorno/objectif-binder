import { http, HttpResponse } from 'msw'
import { setupServer } from 'msw/node'
import { cardPage, demoCards, demoGame, demoIdentities, demoRarities, demoSets, identityPage } from './fixtures'

/**
 * Stand-in for the API: a small catalogue that always answers successfully,
 * visited by someone who is not signed in.
 * A test needing something else (an error, an empty result, a look at the
 * request) overrides the route with `server.use(...)`; the override is
 * dropped after the test.
 */
const handlers = [
  // Open, as in development; a test of a closed instance says otherwise.
  http.get('*/api/auth/registration', () => HttpResponse.json({ enabled: true })),
  http.get('*/api/games', () => HttpResponse.json([demoGame])),
  http.get('*/api/games/:slug/sets', () => HttpResponse.json(demoSets)),
  http.get('*/api/games/:slug/rarities', () => HttpResponse.json(demoRarities)),
  http.get('*/api/games/:slug/identity-groups', () => HttpResponse.json([])),
  // Nothing entered for any set unless a test says otherwise.
  http.get('*/api/admin/games/:slug/set-progress', () => HttpResponse.json([])),
  http.get('*/api/cards', () => HttpResponse.json(cardPage(demoCards))),
  http.get('*/api/cards/:id/price', () => HttpResponse.json({ price: null })),
  http.get('*/api/cards/:id', ({ params }) => {
    const card = demoCards.find((candidate) => candidate.id === params.id)

    return card ? HttpResponse.json(card) : HttpResponse.json({ error: 'Card not found.' }, { status: 404 })
  }),
  http.get('*/api/identities', () => HttpResponse.json(identityPage(demoIdentities))),
  http.get('*/api/identities/:id', ({ params }) => {
    const identity = demoIdentities.find((candidate) => candidate.id === params.id)

    return identity
      ? HttpResponse.json({ id: identity.id, name: identity.name, sortOrder: identity.sortOrder })
      : HttpResponse.json({ error: 'Identity not found.' }, { status: 404 })
  }),
  // An empty collection unless a test fills one with haveCollection() (see collection.ts).
  http.get('*/api/collection', () =>
    HttpResponse.json({ data: [], meta: { total: 0, page: 1, limit: 20, totalPages: 0 } }),
  ),
  http.get('*/api/collection/cards/:id', () => HttpResponse.json({ data: [] })),
  http.get('*/api/collection/identities', () => HttpResponse.json({ totalIdentities: 2, startedIdentities: 0, ownedByIdentity: {}, ownedImageByIdentity: {}, ownedWithoutIdentity: 0 })),
  // Owning nothing, everything is missing.
  http.get('*/api/collection/missing', () => HttpResponse.json(cardPage(demoCards))),
  http.get('*/api/collection/completion', () => HttpResponse.json({ total: 0, owned: 0, ownedOnPage: {} })),
  // Nobody is signed in unless a test says so with signInAs() (see session.ts).
  http.post('*/api/auth/refresh', () =>
    HttpResponse.json({ error: 'Invalid or expired refresh token.' }, { status: 401 }),
  ),
  http.get('*/api/me', () => HttpResponse.json({ error: 'Authentication required.' }, { status: 401 })),
  http.post('*/api/auth/logout', () => new HttpResponse(null, { status: 204 })),
]

export const server = setupServer(...handlers)
