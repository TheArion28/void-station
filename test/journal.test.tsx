import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { makeMock, type Mock } from './server-mock'

// 0.1b-8B : rapport de retour et journal de bord. Le serveur décide de tout : le front affiche, et ne renvoie que la borne
// reçue, des identifiants de notification ou un réglage. Rien de ce bloc ne doit gêner la station.

async function loadApp() {
  vi.resetModules()
  const mod = await import('../src/App')
  return mod.default
}

function setup(patch: Partial<Mock['state']> = {}) {
  const mock = makeMock()
  Object.assign(mock.state, { loggedIn: true, csrf: 'csrf-2' }, patch)
  vi.stubGlobal('fetch', mock.fetch)
  return mock
}

const REPORT = {
  away_seconds: 7500, metal: 120, relay_repaired: 1, faults: 1, faults_ended: 1, shed_minutes: 20, storage_full: 0, battery_percent: 42,
}
const NOTES: Mock['state']['notifications'] = [
  { id: 11, kind: 'fault_started', priority: 'critical', params: [30, 0, 0, 0], at: 1797500300, read: false },
  { id: 12, kind: 'relay_repaired', priority: 'info', params: [0, 0, 0, 0], at: 1797500200, read: false },
  { id: 13, kind: 'fault_ended', priority: 'important', params: [20, 0, 0, 0], at: 1797500100, read: true },
]

describe('journal du joueur (0.1b-8B)', () => {
  it('rapport de retour : lignes constatees, acquittement avec la borne recue telle quelle', async () => {
    const mock = setup({ report: REPORT, until: 1797512345 })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)

    const box = await screen.findByRole('region', { name: 'Pendant votre absence' })
    const text = box.textContent ?? ''
    expect(text).toContain('Absence : 2 h 05.')
    expect(text).toContain('120 unités de métal extraites.')
    expect(text).toContain('Relais réparé')
    expect(text).toContain('Pannes de réacteur survenues : 1.')
    expect(text).toContain('Extracteur délesté pendant 20 min')
    expect(text).toContain('Batterie : 42 %.')
    expect(text).not.toContain('Stock de métal plein') // rien d'inventé : 0 stock plein
    // Dans le panneau de station, donc dans la grille de layout.css sur petit écran
    expect(box.closest('.side')).not.toBeNull()

    await user.click(within(box).getByRole('button', { name: 'Compris' }))
    expect(mock.state.acked).toEqual([1797512345])
    await waitFor(() => expect(screen.queryByRole('region', { name: 'Pendant votre absence' })).toBeNull())
    expect(mock.state.calls).toContain('POST /api/report/ack')
  })

  it('pas de rapport quand le serveur n\'en renvoie pas', async () => {
    setup({ report: null })
    const App = await loadApp()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    await screen.findByRole('region', { name: 'Journal de bord' })
    expect(screen.queryByRole('region', { name: 'Pendant votre absence' })).toBeNull()
  })

  it('journal de bord : textes choisis par le front, priorite en toutes lettres, marquer lu par identifiant', async () => {
    const mock = setup({ notifications: NOTES.map((n) => ({ ...n })) })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)

    const box = await screen.findByRole('region', { name: 'Journal de bord' })
    expect(box.closest('.side')).not.toBeNull()
    await user.click(within(box).getByRole('button', { name: 'Messages : 2 non lus' }))
    const items = within(box).getAllByRole('listitem')
    expect(items).toHaveLength(3)
    expect(items[0].textContent).toContain('Critique')
    expect(items[0].textContent).toContain('Panne de réacteur : production réduite pendant 30 min.')
    expect(items[1].textContent).toContain('Information')
    expect(items[2].textContent).toContain('Extracteur délesté pendant 20 min.')
    expect(within(items[2]).queryByRole('button', { name: 'Marquer comme lu' })).toBeNull() // déjà lu

    await user.click(within(items[0]).getByRole('button', { name: 'Marquer comme lu' }))
    await waitFor(() => expect(within(box).getByRole('button', { name: 'Messages : 1 non lus' })).toBeTruthy())
    expect(mock.state.notifications.find((n) => n.id === 11)?.read).toBe(true)
    expect(mock.state.notifications.find((n) => n.id === 12)?.read).toBe(false)
  })

  it('masquer les informations : jamais les critiques ni les importantes ; tout marquer lu', async () => {
    const mock = setup({ notifications: NOTES.map((n) => ({ ...n })) })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)

    const box = await screen.findByRole('region', { name: 'Journal de bord' })
    await user.click(within(box).getByRole('button', { name: /Messages/ }))
    await user.click(within(box).getByRole('checkbox', { name: 'Masquer les messages d’information' }))
    await waitFor(() => expect(within(box).getAllByRole('listitem')).toHaveLength(2))
    expect(mock.state.mute).toBe(true)
    expect(box.textContent).toContain('Critique')
    expect(box.textContent).toContain('Important')
    expect(box.textContent).not.toContain('Relais réparé')

    await user.click(within(box).getByRole('button', { name: 'Tout marquer comme lu' }))
    await waitFor(() => expect(within(box).getByRole('button', { name: 'Afficher les messages' })).toBeTruthy())
    expect(mock.state.notifications.find((n) => n.id === 12)?.read).toBe(false) // l'information masquée reste non lue
  })

  it('aucun texte venant du serveur ; un type inconnu donne un texte generique', async () => {
    setup({ notifications: [{ id: 21, kind: 'type_futur', priority: 'important', params: [1, 2, 3, 4], at: 1797500000, read: false, text: '<b>injection</b>' }] })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await screen.findByRole('region', { name: 'Journal de bord' })
    await user.click(within(box).getByRole('button', { name: /Messages/ }))
    expect(box.textContent).toContain('Nouveau message de la station.')
    expect(box.textContent).not.toContain('injection')
  })

  it('journal indisponible (500) : la station reste jouable', async () => {
    const mock = setup({ journalDown: true, report: REPORT })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    await waitFor(() => expect(mock.state.calls).toContain('GET /api/inbox'))
    expect(screen.queryByRole('region', { name: 'Pendant votre absence' })).toBeNull()
    expect(screen.queryByRole('region', { name: 'Journal de bord' })).toBeNull()
    await user.click(screen.getByRole('button', { name: 'Réparer le relais (20 métal)' }))
    await waitFor(() => expect(screen.getAllByText('20 / 200').length).toBeGreaterThan(0))
  })

  it('deconnexion : rien du joueur precedent ne reste affiche, meme si le journal ne repond plus', async () => {
    const mock = setup({ report: REPORT, notifications: NOTES.map((n) => ({ ...n })) })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    await screen.findByRole('region', { name: 'Pendant votre absence' })
    await user.click(screen.getByRole('button', { name: 'Se déconnecter' }))
    await screen.findByRole('heading', { name: 'Connexion' })
    // Nouvelle connexion alors que le journal est en panne : l'ancien rapport ne doit pas réapparaître
    mock.state.journalDown = true
    await user.type(screen.getByLabelText('Pseudo ou e-mail'), 'Dorian')
    await user.type(screen.getByLabelText('Mot de passe'), 'Un-Mot-De-Passe-Solide-42')
    await user.click(screen.getByRole('button', { name: 'Se connecter' }))
    await screen.findByRole('heading', { name: 'Ma station' })
    await waitFor(() => expect(mock.state.calls.filter((c) => c === 'GET /api/report')).toHaveLength(2))
    expect(screen.queryByRole('region', { name: 'Pendant votre absence' })).toBeNull()
    expect(screen.queryByRole('region', { name: 'Journal de bord' })).toBeNull()
  })
})
