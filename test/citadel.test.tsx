import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { makeMock, type Mock } from './server-mock'

// 0.2-2 : station de guilde (CITADEL). Les stocks du joueur et de la guilde sont toujours distincts ; un don demande un second
// clic ; le client n'envoie que la quantité et un identifiant de requête, réutilisé si l'envoi est relancé.

type Json = Record<string, unknown>

async function loadApp() {
  vi.resetModules()
  const mod = await import('../src/App')
  return mod.default
}

const SETTINGS = { create_cost: 150, max_members: 20 }
const CITADEL = (patch: Json = {}): Json => ({
  metal: 120, capacity: 5000, daily_cap: 100, given_today: 30, can_give: 70,
  contributions: [{ username: 'Dorian', total: 30 }, { username: 'Ada', total: 90 }],
  recent: [{ username: 'Ada', amount: 90, at: 1 }], ...patch,
})
const MEMBER = (citadel: Json = CITADEL()): Json => ({
  guild: { id: 9, name: 'Ordre du Vide', mode: 'invite', role: 'member', members: [
    { id: 1, username: 'Ada', role: 'founder', joined_at: 1 }, { id: 2, username: 'Dorian', role: 'member', joined_at: 2 },
  ], max_members: 20, pending: [], log: [], can: [] },
  invites: [], requests: [], settings: SETTINGS, citadel,
})
const OUTSIDE: Json = { guild: null, invites: [], requests: [], settings: SETTINGS, citadel: null }

function setup(view: Json, patch: Partial<Mock['state']> = {}) {
  const mock = makeMock()
  Object.assign(mock.state, { loggedIn: true, csrf: 'csrf-2', metal: 200, relay: 'repaired', guild: { view, search: { guilds: [], max_members: 20 }, next: {} } }, patch)
  vi.stubGlobal('fetch', mock.fetch)
  return mock
}

async function openCitadel() {
  const App = await loadApp()
  const user = userEvent.setup()
  render(<App />)
  await screen.findByRole('heading', { name: 'Ma station' })
  await waitFor(() => expect(document.querySelector('.guild')).not.toBeNull())
  await user.click(screen.getByRole('button', { name: 'Station de guilde' }))
  return user
}
const side = () => within(document.querySelector('.side') as HTMLElement)
const hud = () => within(document.querySelector('.hud') as HTMLElement)

describe('station de guilde, CITADEL (0.2-2)', () => {
  it('dissolution en cours (0.2-5) : ni formulaire de don ni événement ; emblème à côté du titre', async () => {
    const view = MEMBER()
    ;(view.guild as Json).dissolving = true
    ;(view.guild as Json).emblem = { symbol: 1, color: 7 }
    view.event = { id: 7, status: 'open', active_snapshot: 3, effective_members: 3, metal_target: 500, analyses_target: 3, analyses_done: 1, my_analysis: false, expires_in: 86400, closed_at: null, unlocks: [] }
    setup(view)
    await openCitadel()
    await waitFor(() => expect(side().getByText(/^Dissolution décidée par la modération/)).toBeTruthy())
    expect(side().getByRole('img', { name: 'Emblème de la guilde : Étoile or' })).toBeTruthy()
    expect(side().queryByLabelText('Quantité')).toBeNull()
    expect(side().queryByRole('button', { name: /analyse/i })).toBeNull()
  })

  it('guilde gelée (0.2-4) : le stock reste visible, mais ni formulaire de don ni événement', async () => {
    const view = MEMBER()
    ;(view.guild as Json).frozen = true
    view.event = { id: 7, status: 'open', active_snapshot: 3, effective_members: 3, metal_target: 500, analyses_target: 3, analyses_done: 1, my_analysis: false, expires_in: 86400, closed_at: null, unlocks: [] }
    setup(view)
    await openCitadel()
    await waitFor(() => expect(side().getByText(/^Guilde gelée par la modération/)).toBeTruthy())
    expect(side().getByText('120 / 5000 métal')).toBeTruthy()
    expect(side().queryByLabelText('Quantité')).toBeNull()
    expect(side().queryByRole('button', { name: /^Donner/ })).toBeNull()
    expect(side().queryByRole('button', { name: /analyse/i })).toBeNull()
  })

  it('hors guilde : un aperçu, sans aucun chiffre de démonstration ni panneau de ma station', async () => {
    setup(OUTSIDE)
    await openCitadel()
    await waitFor(() => expect(side().getByRole('heading', { name: 'Station de guilde' })).toBeTruthy())
    expect(side().getByText(/^Aperçu : la station de guilde s’ouvre/)).toBeTruthy()
    expect(screen.queryByRole('heading', { name: 'Ma station' })).toBeNull()
    expect(hud().getByText('Aperçu')).toBeTruthy()
    expect(document.querySelector('.hud')?.textContent).not.toMatch(/\d/) // aucun stock ni pourcentage inventé
  })

  it('membre : HUD et panneau montrent la guilde ; le stock du joueur reste séparé', async () => {
    setup(MEMBER())
    await openCitadel()
    await waitFor(() => expect(hud().getByText('VOID CITADEL · Ordre du Vide')).toBeTruthy())
    expect(hud().getByText('120 / 5000')).toBeTruthy()
    expect(hud().getByText('2 / 20')).toBeTruthy()
    expect(hud().queryByText('200 / 200')).toBeNull() // le métal du joueur n'est pas sur le HUD de la guilde
    expect(side().getByText('120 / 5000 métal')).toBeTruthy()
    expect(side().getByText('Votre station : 200 métal (stock séparé, jamais mélangé)')).toBeTruthy()
    expect(side().getByText('Vous pouvez encore donner 70 métal aujourd’hui.')).toBeTruthy()
    expect(within(side().getByRole('list', { name: 'Contributions des membres' })).getByText('Ada : 90 métal')).toBeTruthy()
  })

  it('don : second clic de confirmation ; seuls {amount, donation_id} partent ; les deux stocks se mettent à jour', async () => {
    const mock = setup(MEMBER())
    const user = await openCitadel()
    await user.type(await side().findByLabelText('Quantité'), '30')
    await user.click(side().getByRole('button', { name: 'Donner 30 métal' }))
    expect(mock.state.guildBodies).toEqual([]) // premier clic : rien n'est envoyé
    await user.click(side().getByRole('button', { name: 'Confirmer : 30 métal de votre station vont à la guilde' }))
    await waitFor(() => expect(mock.state.guildBodies.length).toBe(1))
    const b = mock.state.guildBodies[0]
    expect(b.path).toBe('/api/guild/donate')
    expect(Object.keys(b.body).sort()).toEqual(['amount', 'donation_id'])
    expect(b.body.amount).toBe(30)
    expect(String(b.body.donation_id)).toMatch(/^[A-Za-z0-9-]{16,40}$/)
    await waitFor(() => expect(side().getByText('150 / 5000 métal')).toBeTruthy())
    expect(side().getByText('Votre station : 170 métal (stock séparé, jamais mélangé)')).toBeTruthy()
    expect(hud().getByText('150 / 5000')).toBeTruthy()
    // 0.2-6 : le message dit ce qui a été donné (et non le « C'est fait. » générique des autres actions)
    expect(side().getByRole('status').textContent).toBe('Don enregistré : 30 métal.')
    expect(side().queryByText('C’est fait.')).toBeNull()
  })

  it('envoi en échec puis relancé : le MÊME identifiant est renvoyé (pas de double don possible)', async () => {
    const mock = setup(MEMBER())
    mock.state.guild!.next['/api/guild/donate'] = { status: 500, body: { error: 'server_error' } }
    const user = await openCitadel()
    await user.type(await side().findByLabelText('Quantité'), '20')
    await user.click(side().getByRole('button', { name: 'Donner 20 métal' }))
    const confirm = () => side().getByRole('button', { name: 'Confirmer : 20 métal de votre station vont à la guilde' })
    await user.click(confirm())
    await waitFor(() => expect(mock.state.guildBodies.length).toBe(1))
    await user.click(await waitFor(confirm))
    await waitFor(() => expect(mock.state.guildBodies.length).toBe(2))
    expect(mock.state.guildBodies[1].body.donation_id).toBe(mock.state.guildBodies[0].body.donation_id)
  })

  it('au-delà de ce qui reste à donner aujourd’hui : bouton bloqué (assez de métal pourtant)', async () => {
    setup(MEMBER(), { metal: 200 })
    const user = await openCitadel()
    const input = await side().findByLabelText('Quantité')
    await user.type(input, '80')
    expect((side().getByRole('button', { name: /^Donner/ }) as HTMLButtonElement).disabled).toBe(true) // 80 > 70 restants
    await user.clear(input)
    await user.type(input, '70')
    expect((side().getByRole('button', { name: 'Donner 70 métal' }) as HTMLButtonElement).disabled).toBe(false)
  })

  it('au-delà de mon métal : bouton bloqué ; chiffres seulement', async () => {
    setup(MEMBER(), { metal: 50 })
    const user = await openCitadel()
    const input = await side().findByLabelText('Quantité')
    await user.type(input, '60')
    expect((side().getByRole('button', { name: /^Donner/ }) as HTMLButtonElement).disabled).toBe(true) // 60 > 50 de métal
    await user.clear(input)
    await user.type(input, '4a0')
    expect((input as HTMLInputElement).value).toBe('40') // chiffres seulement
  })

  it('plafond atteint : plus de champ, explication ; refus du serveur affiché en français', async () => {
    setup(MEMBER(CITADEL({ given_today: 100, can_give: 0 })))
    await openCitadel()
    expect(await side().findByText('Vous avez donné le maximum pour aujourd’hui (100 métal).')).toBeTruthy()
    expect(side().queryByLabelText('Quantité')).toBeNull()
  })

  it('refus du serveur (plafond) : message, et rien d’inventé', async () => {
    const mock = setup(MEMBER())
    mock.state.guild!.next['/api/guild/donate'] = { status: 409, body: { error: 'donation_cap' } }
    const user = await openCitadel()
    await user.type(await side().findByLabelText('Quantité'), '10')
    await user.click(side().getByRole('button', { name: 'Donner 10 métal' }))
    await user.click(side().getByRole('button', { name: /^Confirmer/ }))
    expect(await side().findByText('Plafond de dons atteint pour ces 24 heures.')).toBeTruthy()
    expect(side().getByText('120 / 5000 métal')).toBeTruthy()
  })

  it('revenir à ma station : le panneau de ma station revient', async () => {
    setup(MEMBER())
    const user = await openCitadel()
    await user.click(await side().findByRole('button', { name: 'Revenir à ma station' }))
    expect(await screen.findByRole('heading', { name: 'Ma station' })).toBeTruthy()
  })
})
