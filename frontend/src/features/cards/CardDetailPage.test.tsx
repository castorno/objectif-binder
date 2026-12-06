import { screen, waitFor, within } from '@testing-library/react'
import { http, HttpResponse } from 'msw'
import { beforeEach, describe, expect, it } from 'vitest'
import { emberFox, mistOwl } from '../../test/fixtures'
import { renderApp } from '../../test/render'
import { server } from '../../test/server'
import { signInAs } from '../../test/session'

describe('CardDetailPage', () => {
  // The catalog is for signed-in users only.
  beforeEach(() => {
    signInAs()
  })

  it('announces the loading, then shows the card', async () => {
    renderApp(`/cards/${emberFox.id}`)

    // The session is restored first, with a loading message of its own.
    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Chargement de la carte…'))

    expect(await screen.findByRole('heading', { level: 1, name: 'Renard de braise' })).toBeInTheDocument()
    // The name of the set is a link: the line is read as a whole.
    expect(screen.getByRole('link', { name: 'Aube' }).closest('p')).toHaveTextContent('Aube (AUB) · n° 012')
    expect(screen.getByText(/1 chance sur 100/)).toBeInTheDocument()
    expect(document.title).toBe('Renard de braise — Objectif Binder')
  })

  it('leads to the other cards of the set', async () => {
    const { router, user } = renderApp(`/cards/${emberFox.id}`)

    await user.click(await screen.findByRole('link', { name: emberFox.setName }))

    expect(router.state.location.pathname).toBe('/')
    expect(router.state.location.search).toBe(`?game=${emberFox.gameSlug}&set=${emberFox.setCode}`)
  })

  it('leads a card of a sub-set to the set it comes in the boosters of', async () => {
    server.use(
      http.get('*/api/cards/:id', () =>
        HttpResponse.json({ ...emberFox, setName: 'Galerie Aube', setCode: 'AUB-G', mainSetName: 'Aube', mainSetCode: 'AUB' }),
      ),
    )
    const { router, user } = renderApp(`/cards/${emberFox.id}`)

    // The main set is named and linked; the code and number stay those of the card.
    const link = await screen.findByRole('link', { name: 'Aube' })
    expect(link.closest('p')).toHaveTextContent('Aube (AUB-G) · n° 012')
    expect(screen.queryByRole('link', { name: 'Galerie Aube' })).not.toBeInTheDocument()

    await user.click(link)
    expect(router.state.location.search).toBe('?game=demo&set=AUB')
  })

  it('says when the set of the card came out, if that is known', async () => {
    renderApp(`/cards/${emberFox.id}`)
    expect(await screen.findByText(/sortie en janvier 2026/)).toBeInTheDocument()
  })

  it('says nothing about a release date it does not have', async () => {
    renderApp(`/cards/${mistOwl.id}`)
    await screen.findByRole('heading', { name: mistOwl.name })
    expect(screen.queryByText(/sortie en/)).not.toBeInTheDocument()
  })

  it('lists the attributes, joining multiple values', async () => {
    renderApp(`/cards/${emberFox.id}`)

    const attributes = within(await screen.findByRole('region', { name: 'Caractéristiques' }))

    expect(attributes.getAllByRole('term').map((term) => term.textContent)).toEqual(['type', 'attaques'])
    expect(attributes.getByText('Feu')).toBeInTheDocument()
    expect(attributes.getByText('Griffe, Flammèche')).toBeInTheDocument()
  })

  it('leaves out the attributes section for a card without any', async () => {
    renderApp(`/cards/${mistOwl.id}`)

    await screen.findByRole('heading', { level: 1, name: 'Chouette des brumes' })

    expect(screen.queryByRole('region', { name: 'Caractéristiques' })).not.toBeInTheDocument()
    expect(screen.getByText(/n'est pas renseigné pour l'extension Crépuscule/)).toBeInTheDocument()
  })

  it('explains that an unknown card does not exist, without offering to retry', async () => {
    renderApp('/cards/unknown')

    expect(await screen.findByRole('heading', { name: 'Carte introuvable' })).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Réessayer' })).not.toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Retour au catalogue' })).toHaveAttribute('href', '/')
    expect(document.title).toBe('Carte introuvable — Objectif Binder')
  })

  it('reports a server error and recovers when retrying', async () => {
    let apiIsDown = true
    server.use(
      http.get('*/api/cards/:id', () =>
        apiIsDown ? HttpResponse.json({ error: 'Internal error.' }, { status: 500 }) : HttpResponse.json(emberFox),
      ),
    )
    const { user } = renderApp(`/cards/${emberFox.id}`)

    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('Impossible de charger la carte')

    apiIsDown = false
    await user.click(within(alert).getByRole('button', { name: 'Réessayer' }))

    expect(await screen.findByRole('heading', { level: 1, name: 'Renard de braise' })).toBeInTheDocument()
  })

  it('links back to the catalogue when opened directly', async () => {
    renderApp(`/cards/${emberFox.id}`)

    await screen.findByRole('heading', { level: 1, name: 'Renard de braise' })

    expect(screen.getByRole('link', { name: 'Retour au catalogue' })).toHaveAttribute('href', '/')
  })
})
