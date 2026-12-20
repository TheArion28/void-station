import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { makeMock, type Mock } from './server-mock'
import { itemText } from '../src/ui/journalText'

// 0.2-5 : cycle de vie des guildes vu par le joueur. Le serveur décide de tout (succession, partage, catalogue) ; le front
// n'envoie que deux numéros pour l'emblème et n'affiche que les entiers reçus (métal versé, perdu).

type Json = Record<string, unknown>

async function loadApp() {
  vi.resetModules()
  const mod = await import('../src/App')
  return mod.default
}

const SETTINGS = { create_cost: 150, max_members: 20 }
const FOUNDER_ALONE = [{ id: 1, username: 'Dorian', role: 'founder', joined_at: 1 }]
const MEMBERS = [
  { id: 1, username: 'Dorian', role: 'founder', joined_at: 1 },
  { id: 2, username: 'Ada', role: 'officer', joined_at: 2 },
]
const BASE = { frozen: false, dissolving: false, emblem: null, emblem_unlocked: false }
const INSIDE = (role: string, can: string[], members: Json[] = MEMBERS, extra: Json = {}): Json => ({
  guild: { id: 9, name: 'Ordre du Vide', mode: 'invite', role, members, max_members: 20, pending: [], log: [], can, ...BASE, ...extra },
  invites: [], requests: [], settings: SETTINGS,
})
const OUTSIDE = (extra: Json = {}): Json => ({ guild: null, invites: [], requests: [], settings: SETTINGS, ...extra })

function setup(view: Json, patch: Partial<Mock['state']> = {}) {
  const mock = makeMock()
  Object.assign(mock.state, { loggedIn: true, username: 'Dorian', csrf: 'csrf-2', guild: { view, search: { guilds: [], max_members: 20 }, next: {} } }, patch)
  vi.stubGlobal('fetch', mock.fetch)
  return mock
}

const guildBox = async () => {
  const box = await screen.findByText(/^Guilde/, { selector: 'summary' })
  const details = box.closest('details') as HTMLDetailsElement
  details.open = true
  return within(details)
}

describe('cycle de vie des guildes (0.2-5)', () => {
  it('dissolution par la modération en cours : bandeau, aucune action, pas même quitter', async () => {
    setup(INSIDE('member', [], MEMBERS, { dissolving: true, log: [{ action: 'dissolving', actor: null, target: null, detail: 'active', at: 2 }] }))
    const App = await loadApp()
    render(<App />)
    const box = await guildBox()
    expect(box.getByText(/^Dissolution décidée par la modération/)).toBeTruthy()
    expect(box.queryByRole('button', { name: /Quitter/ })).toBeNull()
    expect(box.getByText('La modération a décidé la dissolution de la guilde.')).toBeTruthy()
    expect(document.body.textContent).not.toMatch(/\bactive\b/) // le détail technique n'est jamais affiché
  })

  it('emblème : le fondateur choisit dans le catalogue ; seuls deux numéros partent au serveur', async () => {
    const mock = setup(INSIDE('founder', ['invite', 'set_emblem'], MEMBERS, { emblem_unlocked: true }))
    mock.state.guild!.next['/api/guild/emblem'] = { status: 200, body: INSIDE('founder', ['invite', 'set_emblem'], MEMBERS, { emblem_unlocked: true, emblem: { symbol: 3, color: 3 } }) }
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await guildBox()
    expect(box.queryByRole('img', { name: /^Emblème de la guilde/ })).toBeNull()
    await user.click(box.getByText('Choisir l’emblème de la guilde'))
    await user.selectOptions(box.getByLabelText('Symbole'), 'Comète')
    await user.selectOptions(box.getByLabelText('Couleur'), 'émeraude')
    await user.click(box.getByRole('button', { name: 'Enregistrer l’emblème' }))
    await waitFor(() => expect(mock.state.guildBodies).toEqual([{ path: '/api/guild/emblem', body: { symbol: 3, color: 3 } }]))
    expect(await box.findByRole('img', { name: 'Emblème de la guilde : Comète émeraude' })).toBeTruthy()
    expect(box.getByRole('button', { name: 'Enregistrer l’emblème' }).hasAttribute('disabled')).toBe(true) // même choix : rien à envoyer
  })

  it('emblème : sans « set_emblem » dans la liste du serveur, aucun sélecteur (officier, ou réacteur non restauré)', async () => {
    setup(INSIDE('officer', ['invite'], MEMBERS, { emblem: { symbol: 9, color: 4 }, emblem_unlocked: true }))
    const App = await loadApp()
    render(<App />)
    const box = await guildBox()
    expect(box.getByRole('img', { name: 'Emblème de la guilde : Éclair rubis' })).toBeTruthy()
    expect(box.queryByText(/^Choisir l’emblème|^Changer l’emblème/)).toBeNull()
  })

  it('fondateur seul qui part : la part versée et la perte faute de place, telles que le serveur les donne', async () => {
    const mock = setup(INSIDE('founder', ['invite'], FOUNDER_ALONE))
    mock.state.guild!.next['/api/guild/leave'] = { status: 200, body: OUTSIDE({ dissolution: { paid: 150, lost: 20 } }) }
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await guildBox()
    expect(box.getByText(/^Partir dissout la guilde : son stock vous revient/)).toBeTruthy()
    await user.click(box.getByRole('button', { name: 'Quitter et dissoudre la guilde' }))
    await user.click(box.getByRole('button', { name: 'Confirmer : Quitter et dissoudre la guilde' }))
    expect(await screen.findByText(/^Guilde dissoute : 150 métal versé dans votre stock\. 20 métal perdu faute de place\./)).toBeTruthy()
    expect(mock.state.guildBodies).toEqual([{ path: '/api/guild/leave', body: {} }])
  })

  it('fondateur seul d’une guilde gelée : prévenu que le stock est perdu', async () => {
    setup(INSIDE('founder', [], FOUNDER_ALONE, { frozen: true }))
    const App = await loadApp()
    render(<App />)
    const box = await guildBox()
    expect(box.getByText('Partir dissout la guilde. Elle est gelée par la modération : son stock est perdu.')).toBeTruthy()
  })

  it('historique : succession et emblème en français', async () => {
    setup(INSIDE('member', [], MEMBERS, { log: [
      { action: 'founder_succeeded', actor: null, target: 'Ada', detail: 'auto', at: 3 },
      { action: 'emblem_set', actor: 'Ada', target: null, detail: '3:5', at: 2 },
    ] }))
    const App = await loadApp()
    render(<App />)
    const box = await guildBox()
    expect(box.getByText('Ada devient commandant : le commandant précédent était absent depuis trop longtemps.')).toBeTruthy()
    expect(box.getByText('Ada a choisi l’emblème de la guilde.')).toBeTruthy()
    expect(document.body.textContent).not.toContain('3:5')
  })

  it('notifications : succession et dissolution, textes du front avec les seuls entiers reçus', () => {
    const n = (kind: string, params: number[]) => itemText({ id: 1, kind, priority: 'important', params, at: 0, read: false })
    expect(n('guild_founder_succeeded', [9, 0, 0, 0])).toContain('Vous êtes maintenant commandant')
    expect(n('guild_founder_replaced', [9, 0, 0, 0])).toContain('Vous restez capitaine')
    expect(n('guild_dissolved', [9, 120, 0, 0])).toBe('Votre guilde a été dissoute : 120 métal de son stock a été versé dans le vôtre.')
    expect(n('guild_dissolved', [9, 20, 80, 0])).toBe('Votre guilde a été dissoute : 20 métal de son stock a été versé dans le vôtre. 80 métal perdu faute de place.')
    expect(n('guild_dissolved', [9, 0, 0, 0])).toBe('Votre guilde a été dissoute. Aucune part de son stock ne vous a été versée.')
  })
})
