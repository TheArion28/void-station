import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { makeMock, type Mock } from './server-mock'
import { itemText } from '../src/ui/journalText'

// 0.2-1 : guildes. Le serveur décide du coût, de la limite et des droits ; le front n'envoie qu'un nom et un mode, un pseudo ou
// des identifiants, et n'affiche que les boutons permis par la liste « can » du serveur. Tout vit DANS le panneau de station.

type Json = Record<string, unknown>

async function loadApp() {
  vi.resetModules()
  const mod = await import('../src/App')
  return mod.default
}

const SETTINGS = { create_cost: 150, max_members: 20 }
const OUTSIDE = (extra: Json = {}): Json => ({ guild: null, invites: [], requests: [], settings: SETTINGS, ...extra })
const MEMBERS = [
  { id: 1, username: 'Dorian', role: 'founder', joined_at: 1 },
  { id: 2, username: 'Ada', role: 'officer', joined_at: 2 },
  { id: 3, username: 'Bob', role: 'member', joined_at: 3 },
]
const INSIDE = (role: 'founder' | 'officer' | 'member', can: string[], members: Json[] = MEMBERS, extra: Json = {}): Json => ({
  guild: { id: 9, name: 'Ordre du Vide', mode: 'invite', role, members, max_members: 20, pending: [], log: [], can, ...extra },
  invites: [], requests: [], settings: SETTINGS,
})
const FOUNDER_CAN = ['invite', 'answer', 'cancel', 'kick_member', 'kick_officer', 'set_role', 'transfer', 'set_mode']

function setup(view: Json, patch: Partial<Mock['state']> = {}) {
  const mock = makeMock()
  Object.assign(mock.state, { loggedIn: true, csrf: 'csrf-2', guild: { view, search: { guilds: [], max_members: 20 }, next: {} } }, patch)
  vi.stubGlobal('fetch', mock.fetch)
  return mock
}

const guildBox = async () => {
  const box = await screen.findByText(/^Guilde/, { selector: 'summary' })
  const details = box.closest('details') as HTMLDetailsElement
  details.open = true
  expect(details.closest('.side')).not.toBeNull() // dans la grille de layout.css, jamais un bloc flottant
  return within(details)
}

describe('guildes (0.2-1)', () => {
  it('route absente (serveur antérieur) : aucun bloc Guilde, la station reste normale', async () => {
    const mock = makeMock()
    Object.assign(mock.state, { loggedIn: true, csrf: 'csrf-2' })
    vi.stubGlobal('fetch', mock.fetch)
    const App = await loadApp()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    await waitFor(() => expect(mock.state.calls).toContain('GET /api/guild'))
    expect(screen.queryByText(/^Guilde/, { selector: 'summary' })).toBeNull()
  })

  it('fonder : bouton bloqué tant que le relais n\'est pas réparé', async () => {
    setup(OUTSIDE(), { relay: 'broken', metal: 200 })
    const App = await loadApp()
    render(<App />)
    const box = await guildBox()
    const user = userEvent.setup()
    await user.type(box.getByLabelText('Nom de la guilde'), 'Ordre du Vide')
    expect((box.getByRole('button', { name: 'Fonder (150 métal)' }) as HTMLButtonElement).disabled).toBe(true)
    expect(box.getByText('Réparez d’abord le relais de votre station.')).toBeTruthy()
  })

  it('fonder : seuls le nom et le mode sont envoyés ; le métal affiché vient de la station renvoyée', async () => {
    const mock = setup(OUTSIDE(), { relay: 'repaired', metal: 200 })
    mock.state.guild!.next['/api/guild/create'] = { status: 200, body: INSIDE('founder', FOUNDER_CAN, [MEMBERS[0]]) }
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await guildBox()
    await user.type(box.getByLabelText('Nom de la guilde'), '  Ordre du Vide ')
    await user.selectOptions(box.getByLabelText('Entrée'), 'open')
    await user.click(box.getByRole('button', { name: 'Fonder (150 métal)' }))
    await waitFor(() => expect(mock.state.guildBodies.length).toBe(1))
    expect(mock.state.guildBodies[0]).toEqual({ path: '/api/guild/create', body: { name: 'Ordre du Vide', mode: 'open' } })
    await waitFor(() => expect(screen.getByText(/^Guilde : Ordre du Vide/, { selector: 'summary' })).toBeTruthy())
    expect(within(document.querySelector('.side') as HTMLElement).getByText('50 / 200')).toBeTruthy()
  })

  it('fonder sans assez de métal : bouton bloqué et explication', async () => {
    setup(OUTSIDE(), { relay: 'repaired', metal: 100 })
    const App = await loadApp()
    render(<App />)
    const box = await guildBox()
    await userEvent.setup().type(box.getByLabelText('Nom de la guilde'), 'Ordre du Vide')
    expect((box.getByRole('button', { name: 'Fonder (150 métal)' }) as HTMLButtonElement).disabled).toBe(true)
    expect(box.getByText('Il faut 150 métal pour fonder une guilde.')).toBeTruthy()
  })

  it('refus du serveur (nom pris) : message en français, aucun état inventé', async () => {
    const mock = setup(OUTSIDE(), { relay: 'repaired', metal: 200 })
    mock.state.guild!.next['/api/guild/create'] = { status: 409, body: { error: 'guild_name_taken' } }
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await guildBox()
    await user.type(box.getByLabelText('Nom de la guilde'), 'Ordre du Vide')
    await user.click(box.getByRole('button', { name: 'Fonder (150 métal)' }))
    expect(await box.findByRole('alert')).toHaveProperty('textContent', 'Ce nom de guilde est déjà pris.')
    expect(screen.queryByText(/^Guilde : /, { selector: 'summary' })).toBeNull()
    expect(within(document.querySelector('.side') as HTMLElement).getByText('200 / 200')).toBeTruthy()
  })

  it('invitation reçue : visible dans le titre ; accepter envoie {request_id, accept:true}', async () => {
    const mock = setup(OUTSIDE({ invites: [{ id: 44, guild_id: 9, guild_name: 'Ordre du Vide', members: 3, expires_in: 600 }] }))
    mock.state.guild!.next['/api/guild/answer'] = { status: 200, body: INSIDE('member', []) }
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    await screen.findByText('Guilde (1)', { selector: 'summary' })
    const box = await guildBox()
    expect(box.getByText('Ordre du Vide (3 membres)')).toBeTruthy()
    await user.click(box.getByRole('button', { name: 'Accepter' }))
    await waitFor(() => expect(mock.state.guildBodies).toEqual([{ path: '/api/guild/answer', body: { request_id: 44, accept: true } }]))
    await screen.findByText(/^Guilde : Ordre du Vide/, { selector: 'summary' })
  })

  it('fondateur : boutons selon les rôles ; exclure demande une confirmation (second clic)', async () => {
    const mock = setup(INSIDE('founder', FOUNDER_CAN))
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await guildBox()
    const row = (name: string) => within(box.getByText(new RegExp(`^${name} :`)).closest('li') as HTMLElement)
    expect(row('Dorian').queryAllByRole('button')).toHaveLength(0) // soi-même : aucune action
    expect(row('Ada').getByRole('button', { name: 'Transmettre le rôle de fondateur' })).toBeTruthy()
    expect(row('Ada').getByRole('button', { name: 'Rétrograder' })).toBeTruthy()
    expect(row('Bob').queryByRole('button', { name: 'Transmettre le rôle de fondateur' })).toBeNull() // un membre n'est pas officier
    expect(row('Bob').getByRole('button', { name: 'Nommer officier' })).toBeTruthy()
    await user.click(row('Bob').getByRole('button', { name: 'Exclure' }))
    expect(mock.state.guildBodies).toEqual([]) // premier clic : rien n'est envoyé
    await user.click(row('Bob').getByRole('button', { name: 'Confirmer : Exclure' }))
    await waitFor(() => expect(mock.state.guildBodies).toEqual([{ path: '/api/guild/kick', body: { user_id: 3 } }]))
    expect(box.getByText('Pour partir, transmettez d’abord le rôle de fondateur à un officier.')).toBeTruthy()
    expect(box.queryByRole('button', { name: /Quitter/ })).toBeNull()
    expect(box.getByLabelText('Mode d’entrée')).toBeTruthy()
  })

  it('officier : invite et exclut un membre, mais pas un officier ni le fondateur ; ne nomme pas', async () => {
    const mock = setup(INSIDE('officer', ['invite', 'answer', 'cancel', 'kick_member'], [
      MEMBERS[0], { id: 2, username: 'Dorian', role: 'officer', joined_at: 2 }, { id: 4, username: 'Cyd', role: 'officer', joined_at: 4 }, MEMBERS[2],
    ].map((m, i) => (i === 0 ? { ...m, username: 'Zoé' } : m))))
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await guildBox()
    const row = (name: string) => within(box.getByText(new RegExp(`^${name} :`)).closest('li') as HTMLElement)
    expect(row('Zoé').queryAllByRole('button')).toHaveLength(0)
    expect(row('Cyd').queryAllByRole('button')).toHaveLength(0)
    expect(row('Bob').getByRole('button', { name: 'Exclure' })).toBeTruthy()
    expect(row('Bob').queryByRole('button', { name: 'Nommer officier' })).toBeNull()
    expect(box.queryByLabelText('Mode d’entrée')).toBeNull()
    await user.type(box.getByLabelText('Pseudo du joueur'), ' Eve ')
    await user.click(box.getByRole('button', { name: 'Inviter' }))
    await waitFor(() => expect(mock.state.guildBodies).toEqual([{ path: '/api/guild/invite', body: { username: 'Eve' } }]))
  })

  it('simple membre : aucune action sur les autres, peut quitter (avec confirmation)', async () => {
    const mock = setup(INSIDE('member', [], MEMBERS.map((m, i) => (i === 2 ? { ...m, username: 'Dorian' } : i === 0 ? { ...m, username: 'Zoé' } : m))))
    mock.state.guild!.next['/api/guild/leave'] = { status: 200, body: OUTSIDE() }
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await guildBox()
    expect(box.queryByLabelText('Pseudo du joueur')).toBeNull()
    expect(box.queryByRole('button', { name: 'Exclure' })).toBeNull()
    await user.click(box.getByRole('button', { name: 'Quitter la guilde' }))
    expect(mock.state.guildBodies).toEqual([])
    await user.click(box.getByRole('button', { name: 'Confirmer : Quitter la guilde' }))
    await waitFor(() => expect(mock.state.guildBodies).toEqual([{ path: '/api/guild/leave', body: {} }]))
    await screen.findByText('Guilde', { selector: 'summary' })
  })

  it('guilde gelée (0.2-4) : bandeau, aucune action, quitter reste possible ; historique de modération en français', async () => {
    const log = [
      { action: 'frozen', actor: null, target: null, detail: 'hq', at: 3 },
      { action: 'renamed', actor: null, target: null, detail: 'hq', at: 2 },
    ]
    const mock = setup(INSIDE('member', [], MEMBERS.map((m, i) => (i === 2 ? { ...m, username: 'Dorian' } : i === 0 ? { ...m, username: 'Zoé' } : m)), { frozen: true, log }))
    mock.state.guild!.next['/api/guild/leave'] = { status: 200, body: OUTSIDE() }
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await guildBox()
    expect(box.getByText(/^Guilde gelée par la modération/)).toBeTruthy()
    expect(box.queryByLabelText('Pseudo du joueur')).toBeNull()
    expect(box.queryByRole('button', { name: 'Exclure' })).toBeNull()
    expect(box.getByText('La modération a gelé la guilde.')).toBeTruthy()
    expect(box.getByText('La modération a renommé la guilde.')).toBeTruthy()
    expect(document.body.textContent).not.toMatch(/\bhq\b/) // le détail technique du serveur n'est jamais affiché
    await user.click(box.getByRole('button', { name: 'Quitter la guilde' }))
    await user.click(box.getByRole('button', { name: 'Confirmer : Quitter la guilde' }))
    await waitFor(() => expect(mock.state.guildBodies).toEqual([{ path: '/api/guild/leave', body: {} }]))
  })

  it('guilde non gelée : aucun bandeau de gel', async () => {
    setup(INSIDE('founder', FOUNDER_CAN, MEMBERS, { frozen: false }))
    const App = await loadApp()
    render(<App />)
    const box = await guildBox()
    expect(box.getByLabelText('Pseudo du joueur')).toBeTruthy()
    expect(box.queryByText(/^Guilde gelée/)).toBeNull()
  })

  it('recherche : rejoindre (libre), demander (sur demande), rien pour « sur invitation » ou complète', async () => {
    const mock = setup(OUTSIDE())
    mock.state.guild!.search = {
      guilds: [
        { id: 1, name: 'Libres', mode: 'open', members: 3 },
        { id: 2, name: 'Filtrés', mode: 'request', members: 5 },
        { id: 3, name: 'Fermés', mode: 'invite', members: 2 },
        { id: 4, name: 'Pleins', mode: 'open', members: 20 },
      ],
      max_members: 20,
    }
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await guildBox()
    await user.type(box.getByLabelText('Début du nom'), 'zz')
    await user.click(box.getByRole('button', { name: 'Chercher' }))
    const item = async (name: string) => within((await box.findByText(new RegExp(`^${name} :`))).closest('li') as HTMLElement)
    expect((await item('Libres')).getByRole('button', { name: 'Rejoindre' })).toBeTruthy()
    expect((await item('Filtrés')).getByRole('button', { name: 'Demander' })).toBeTruthy()
    expect((await item('Fermés')).queryAllByRole('button')).toHaveLength(0)
    expect((await item('Pleins')).queryAllByRole('button')).toHaveLength(0)
    expect(mock.state.calls).toContain('GET /api/guilds?q=zz')
    await user.click((await item('Filtrés')).getByRole('button', { name: 'Demander' }))
    await waitFor(() => expect(mock.state.guildBodies).toEqual([{ path: '/api/guild/request', body: { guild_id: 2 } }]))
  })

  it('notifications de guilde : textes en français, aucun texte venu du serveur', () => {
    const n = (kind: string) => itemText({ id: 1, kind, priority: 'important', params: [9, 0, 0, 0], at: 0, read: false })
    expect(n('guild_invite')).toBe('Une guilde vous invite à la rejoindre : voyez le bloc Guilde.')
    expect(n('guild_kicked')).toBe('Vous avez été exclu de votre guilde. Votre station n’est pas touchée.')
    expect(n('guild_accepted')).toContain('acceptée')
    expect(n('guild_request')).toContain('demande')
  })
})
