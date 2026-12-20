import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { makeMock, type Mock } from './server-mock'
import { itemText } from '../src/ui/journalText'

// 0.2-3 : restauration du réacteur. L'objectif vient du serveur (figé à l'ouverture) ; analyser et installer n'envoient aucun corps ;
// l'installation consomme le métal de la guilde : second clic de confirmation ; seuls fondateur et officiers la voient.

type Json = Record<string, unknown>

async function loadApp() {
  vi.resetModules()
  const mod = await import('../src/App')
  return mod.default
}

const EVENT = (patch: Json = {}): Json => ({
  id: 7, status: 'open', active_snapshot: 3, effective_members: 3, metal_target: 500, analyses_target: 3,
  analyses_done: 1, my_analysis: false, expires_in: 6 * 86400 + 23 * 3600 + 120, closed_at: null, unlocks: [], ...patch,
})
const VIEW = (role: 'founder' | 'officer' | 'member', event: Json | null, metal = 120): Json => ({
  guild: { id: 9, name: 'Ordre du Vide', mode: 'invite', role, members: [{ id: 1, username: 'Dorian', role, joined_at: 1 }],
    max_members: 20, pending: [], log: [], can: role === 'member' ? [] : ['install'] },
  invites: [], requests: [], settings: { create_cost: 150, max_members: 20 },
  citadel: { metal, capacity: 5000, daily_cap: 100, given_today: 0, can_give: 100, contributions: [], recent: [] },
  event,
})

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
  const box = within(await screen.findByRole('region', { name: 'Restauration du réacteur' }))
  return { user, box }
}

describe('événement de guilde : restauration du réacteur (0.2-3)', () => {
  it('0.2-6 : après un don, une analyse affiche le message générique (le « Don enregistré » ne reste pas)', async () => {
    setup(VIEW('member', EVENT()))
    const { user, box } = await openCitadel()
    const side = within(document.querySelector('.side') as HTMLElement)
    await user.type(side.getByLabelText('Quantité'), '10')
    await user.click(side.getByRole('button', { name: 'Donner 10 métal' }))
    await user.click(side.getByRole('button', { name: 'Confirmer : 10 métal de votre station vont à la guilde' }))
    await waitFor(() => expect(side.getByRole('status').textContent).toBe('Don enregistré : 10 métal.'))
    await user.click(box.getByRole('button', { name: 'Faire mon analyse' }))
    await waitFor(() => expect(side.getByRole('status').textContent).toBe('C’est fait.'))
  })

  it('membre : objectif figé affiché, progression, temps restant ; analyse sans corps ; pas d’installation', async () => {
    const mock = setup(VIEW('member', EVENT()))
    const { user, box } = await openCitadel()
    expect(box.getByText('Objectif fixé à l’ouverture pour 3 membre(s) actif(s) sur les 7 jours précédents : il ne change plus.')).toBeTruthy()
    expect(box.getByText('120 / 500')).toBeTruthy()
    expect(box.getByText('1 / 3')).toBeTruthy()
    expect(box.getByText('Temps restant : 6 j 23 h')).toBeTruthy()
    expect(box.queryByRole('button', { name: /installation/ })).toBeNull()
    expect(box.getByText('Le commandant ou un capitaine lance l’installation.')).toBeTruthy()
    await user.click(box.getByRole('button', { name: 'Faire mon analyse' }))
    await waitFor(() => expect(mock.state.guildBodies).toEqual([{ path: '/api/guild/event/analyze', body: {} }]))
  })

  it('analyse déjà faite : plus de bouton, un texte', async () => {
    setup(VIEW('member', EVENT({ my_analysis: true, analyses_done: 2 })))
    const { box } = await openCitadel()
    expect(box.getByText('Votre analyse est faite.')).toBeTruthy()
    expect(box.queryByRole('button', { name: 'Faire mon analyse' })).toBeNull()
  })

  it('officier, objectif pas encore atteint : installation bloquée et expliquée', async () => {
    setup(VIEW('officer', EVENT({ analyses_done: 3 }), 499))
    const { box } = await openCitadel()
    expect((box.getByRole('button', { name: 'Lancer l’installation (500 métal de la guilde)' }) as HTMLButtonElement).disabled).toBe(true)
    expect(box.getByText('L’installation demande les analyses et le métal de l’objectif.')).toBeTruthy()
  })

  it('officier, objectif atteint : second clic de confirmation, puis demande sans corps', async () => {
    const mock = setup(VIEW('officer', EVENT({ analyses_done: 3, my_analysis: true }), 500))
    mock.state.guild!.next['/api/guild/event/install'] = { status: 200, body: VIEW('officer', EVENT({ status: 'succeeded', unlocks: ['emblem_reactor', 'storage_bonus'] }), 0) }
    const { user, box } = await openCitadel()
    await user.click(box.getByRole('button', { name: 'Lancer l’installation (500 métal de la guilde)' }))
    expect(mock.state.guildBodies).toEqual([])
    await user.click(box.getByRole('button', { name: 'Confirmer : 500 métal du stock de la guilde seront consommés' }))
    await waitFor(() => expect(mock.state.guildBodies).toEqual([{ path: '/api/guild/event/install', body: {} }]))
    const done = within(await screen.findByRole('region', { name: 'Restauration du réacteur' }))
    expect(await done.findByText('Réacteur restauré. Bravo à la guilde.')).toBeTruthy()
    expect(done.getByText('Emblème collectif « Cœur rallumé »')).toBeTruthy()
    expect(done.getByText('Stock de la guilde agrandi')).toBeTruthy()
  })

  it('échec : message clair, rien de pris', async () => {
    setup(VIEW('founder', EVENT({ status: 'failed', expires_in: 0 })))
    const { box } = await openCitadel()
    expect(box.getByText('Le réacteur n’a pas pu être restauré à temps. Rien n’a été pris ; un nouvel essai s’ouvrira automatiquement.')).toBeTruthy()
    expect(box.queryByRole('button')).toBeNull()
  })

  it('refus du serveur (stock manquant) : message en français', async () => {
    const mock = setup(VIEW('founder', EVENT({ analyses_done: 3 }), 500))
    mock.state.guild!.next['/api/guild/event/install'] = { status: 409, body: { error: 'guild_metal_missing' } }
    const { user, box } = await openCitadel()
    await user.click(box.getByRole('button', { name: /^Lancer/ }))
    await user.click(box.getByRole('button', { name: /^Confirmer/ }))
    expect(await screen.findByText('Le stock de la guilde n’a pas encore le métal de l’objectif.')).toBeTruthy()
  })

  it('notifications de l’événement : textes du front', () => {
    const n = (kind: string) => itemText({ id: 1, kind, priority: 'important', params: [9, 7, 0, 0], at: 0, read: false })
    expect(n('guild_event_opened')).toBe('Un événement de guilde commence : restaurer le réacteur de la station de guilde.')
    expect(n('guild_event_failed')).toContain('Rien n’a été pris')
    expect(n('guild_event_succeeded')).toContain('restauré')
  })
})
