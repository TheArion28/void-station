import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { makeMock, type Mock, type MockEvent } from './server-mock'

// 0.1b-8C : instabilité énergétique et calibration. Le serveur décide de tout (coût, durée, cible cachée, indices, résultat,
// effet) : le front affiche et ne renvoie QUE la valeur essayée. Tout vit DANS le panneau de station (grille de layout.css).

async function loadApp() {
  vi.resetModules()
  const mod = await import('../src/App')
  return mod.default
}

const OPEN = (target: number, tries: number[] = []): MockEvent => ({
  status: 'open', target, tries, endsAt: Date.now() + 86400_000, outcome: null, effectPending: false, bonus: 0,
})

function setup(patch: Partial<Mock['state']> = {}) {
  const mock = makeMock()
  Object.assign(mock.state, { loggedIn: true, csrf: 'csrf-2' }, patch)
  vi.stubGlobal('fetch', mock.fetch)
  return mock
}

// Le HUD affiche aussi le métal et la batterie : on lit toujours dans le panneau de station
const panel = () => within(document.querySelector('.side') as HTMLElement)

describe('instabilité énergétique et calibration (0.1b-8C)', () => {
  it('aucun événement : aucun bloc de calibration, la station reste normale', async () => {
    const mock = setup({ event: null })
    const App = await loadApp()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    await waitFor(() => expect(mock.state.calls).toContain('GET /api/event'))
    expect(screen.queryByRole('region', { name: 'Instabilité énergétique' })).toBeNull()
    expect(screen.queryByRole('group', { name: 'Valeur de calibration' })).toBeNull()
  })

  it('événement ouvert : 7 valeurs, coût, essais, enjeu, décompte ; dans le panneau ; la cible n\'est nulle part', async () => {
    setup({ event: OPEN(5) })
    const App = await loadApp()
    render(<App />)
    const box = await screen.findByRole('region', { name: 'Instabilité énergétique' })
    expect(box.closest('.side')).not.toBeNull() // dans la grille de layout.css, jamais un bloc flottant
    const group = within(box).getByRole('group', { name: 'Valeur de calibration' })
    const buttons = within(group).getAllByRole('button')
    expect(buttons.map((b) => b.textContent)).toEqual(['1', '2', '3', '4', '5', '6', '7'])
    expect((within(group).getByRole('button', { name: 'Calibrer sur 3' }) as HTMLButtonElement).disabled).toBe(false)
    const text = box.textContent ?? ''
    expect(text).toContain('Chaque essai coûte 5 métal. Essais restants : 3 sur 3.')
    expect(text).toContain('Réussite : batterie pleine et 10 métal de prime. Échec : batterie vidée.')
    expect(within(box).getByRole('timer').textContent).toMatch(/^24:00:0\d$|^23:59:5\d$/)
    expect(within(box).queryByRole('list', { name: 'Essais précédents' })).toBeNull() // aucun essai encore
  })

  it('un essai : seul {value} est envoyé, indice « trop bas » affiché, 5 métal débités', async () => {
    const mock = setup({ event: OPEN(5) })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await screen.findByRole('region', { name: 'Instabilité énergétique' })
    await user.click(within(box).getByRole('button', { name: 'Calibrer sur 2' }))
    await waitFor(() => expect(within(box).getByRole('list', { name: 'Essais précédents' }).textContent).toContain('Essai 1 : 2, trop bas.'))
    expect(mock.state.eventBodies).toEqual([{ value: 2 }]) // ni coût, ni solde, ni cible, ni numéro d'essai
    expect(mock.state.metal).toBe(35)
    expect(panel().getByText('35 / 200')).toBeTruthy()
    expect(box.textContent).toContain('Essais restants : 2 sur 3.')
    expect(box.textContent).not.toMatch(/la valeur était/) // la cible n'est révélée qu'à la fin
  })

  it('dichotomie jusqu\'à la réussite : cible révélée, prime, batterie pleine, boutons retirés', async () => {
    const mock = setup({ event: OPEN(6) })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    let box = await screen.findByRole('region', { name: 'Instabilité énergétique' })
    await user.click(within(box).getByRole('button', { name: 'Calibrer sur 4' }))
    await waitFor(() => expect(box.textContent).toContain('Essai 1 : 4, trop bas.'))
    await user.click(within(box).getByRole('button', { name: 'Calibrer sur 6' }))
    await waitFor(() => expect(screen.getByRole('status', { name: 'Instabilité énergétique' }).textContent).toContain('Instabilité maîtrisée : la valeur était 6. Batterie pleine.'))
    box = screen.getByRole('status', { name: 'Instabilité énergétique' })
    expect(box.textContent).toContain('Prime : 10 métal.')
    expect(screen.queryByRole('group', { name: 'Valeur de calibration' })).toBeNull()
    expect(mock.state.metal).toBe(40 - 10 + 10)
    expect(panel().getByRole('meter', { name: 'Batterie' }).getAttribute('aria-valuenow')).toBe('100')
    expect(mock.state.eventBodies).toEqual([{ value: 4 }, { value: 6 }])
  })

  it('3 essais ratés : échec, cible révélée, batterie vidée', async () => {
    const mock = setup({ event: OPEN(7) })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await screen.findByRole('region', { name: 'Instabilité énergétique' })
    for (const v of [1, 2, 3]) await user.click(await within(box).findByRole('button', { name: `Calibrer sur ${v}` }))
    await waitFor(() => expect(screen.getByRole('status', { name: 'Instabilité énergétique' }).textContent).toContain('Instabilité non maîtrisée : la valeur était 7. Batterie vidée.'))
    expect(mock.state.metal).toBe(25)
    expect(panel().getByRole('meter', { name: 'Batterie' }).getAttribute('aria-valuenow')).toBe('0')
  })

  it('métal insuffisant : valeurs désactivées, explication, aucun envoi', async () => {
    const mock = setup({ event: OPEN(5), metal: 4 })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await screen.findByRole('region', { name: 'Instabilité énergétique' })
    const b = within(box).getByRole('button', { name: 'Calibrer sur 3' }) as HTMLButtonElement
    expect(b.disabled).toBe(true)
    expect(box.textContent).toContain('Il faut 5 métal pour tenter une calibration.')
    await user.click(b)
    expect(mock.state.eventBodies).toEqual([])
  })

  it('refus du serveur (événement terminé entre-temps) : message, et l\'état réel est relu', async () => {
    const mock = setup({ event: OPEN(5) })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await screen.findByRole('region', { name: 'Instabilité énergétique' })
    // Le délai expire côté serveur pendant que le joueur regarde
    Object.assign(mock.state.event as MockEvent, { status: 'failed', outcome: 'timeout' })
    await user.click(within(box).getByRole('button', { name: 'Calibrer sur 3' }))
    await waitFor(() => expect(screen.getByRole('status', { name: 'Instabilité énergétique' }).textContent).toContain('Délai dépassé : la valeur était 5. Batterie vidée.'))
    expect(mock.state.metal).toBe(40) // rien de débité
  })

  it('effet en attente pendant une panne : indiqué', async () => {
    setup({ event: { ...OPEN(5, [5]), status: 'succeeded', outcome: 'success', effectPending: true, bonus: 0 } })
    const App = await loadApp()
    render(<App />)
    const box = await screen.findByRole('status', { name: 'Instabilité énergétique' })
    expect(box.textContent).toContain('Instabilité maîtrisée : la valeur était 5.')
    expect(box.textContent).toContain('sera appliqué à la fin de la panne de réacteur')
    expect(box.textContent).not.toContain('Prime')
  })

  it('aucun nouveau minuteur : seulement 1 s (décomptes) et les rythmes existants (5, 15, 60, 90 s)', async () => {
    const delays: number[] = []
    const real = window.setInterval.bind(window)
    vi.spyOn(window, 'setInterval').mockImplementation(((fn: TimerHandler, ms?: number, ...a: unknown[]) => {
      // Seuls les minuteurs créés par le code du jeu (src/) comptent : waitFor/findBy de Testing Library sondent aussi (50 ms)
      if (new Error().stack?.includes('/src/')) delays.push(Number(ms))
      return real(fn, ms, ...a)
    }) as typeof window.setInterval)
    setup({ event: OPEN(5) })
    const App = await loadApp()
    render(<App />)
    await screen.findByRole('region', { name: 'Instabilité énergétique' })
    expect(delays.length).toBeGreaterThan(0) // le filtre ne doit pas tout écarter : il y a bien des minuteurs du jeu
    expect([...new Set(delays)].filter((d) => ![1000, 5000, 15000, 60000, 90000].includes(d))).toEqual([])
    vi.restoreAllMocks()
  })

  it('fin d\'événement : la boîte est relue aussitôt, sans attendre le passage à 90 s', async () => {
    const mock = setup({
      event: OPEN(7),
      notifications: [{ id: 1, kind: 'event_opened', priority: 'important', params: [24, 0, 0, 0], at: 1797500000, read: false }],
    })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const box = await screen.findByRole('region', { name: 'Instabilité énergétique' })
    const journal = await screen.findByRole('region', { name: 'Journal de bord' })
    await within(journal).findByRole('button', { name: 'Messages : 1 non lus' })
    const loads = () => mock.state.calls.filter((c) => c === 'GET /api/inbox').length
    const before = loads()
    for (const v of [1, 2, 3]) await user.click(await within(box).findByRole('button', { name: `Calibrer sur ${v}` }))
    // L'échec est visible dans le journal tout de suite : aucun minuteur n'a été avancé
    await within(journal).findByRole('button', { name: 'Messages : 2 non lus' })
    expect(loads()).toBe(before + 1)
  })

  it('arrivée sur la station : la boîte est lue une seule fois (le premier état connu n\'est pas un changement)', async () => {
    const mock = setup({ notifications: [{ id: 1, kind: 'fault_ended', priority: 'important', params: [12, 0, 0, 0], at: 1797500100, read: false }] })
    const App = await loadApp()
    render(<App />)
    const journal = await screen.findByRole('region', { name: 'Journal de bord' })
    await within(journal).findByRole('button', { name: 'Messages : 1 non lus' })
    await screen.findByRole('heading', { name: 'Ma station' })
    await new Promise((r) => setTimeout(r, 150)) // laisse passer une relecture parasite éventuelle
    expect(mock.state.calls.filter((c) => c === 'GET /api/inbox')).toHaveLength(1)
  })

  it('tout marquer comme lu : envoie la borne vue, un message arrivé depuis reste non lu', async () => {
    const mock = setup({
      notifications: [
        { id: 1, kind: 'fault_ended', priority: 'important', params: [12, 0, 0, 0], at: 1797500100, read: false },
        { id: 2, kind: 'event_opened', priority: 'important', params: [24, 0, 0, 0], at: 1797500200, read: false },
      ],
    })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const journal = await screen.findByRole('region', { name: 'Journal de bord' })
    await user.click(await within(journal).findByRole('button', { name: 'Messages : 2 non lus' }))
    // Un message arrive côté serveur APRÈS la liste affichée (l'événement vient de se terminer, par exemple)
    mock.state.notifications.push({ id: 3, kind: 'event_failed', priority: 'important', params: [1, 0, 0, 0], at: 1797500300, read: false })
    await user.click(within(journal).getByRole('button', { name: 'Tout marquer comme lu' }))
    await waitFor(() => expect(mock.state.readBodies).toHaveLength(1))
    expect(mock.state.readBodies[0]).toEqual({ upto: 2 }) // la borne de la liste vue, jamais « tout »
    expect(mock.state.notifications.map((n) => n.read)).toEqual([true, true, false])
    // La réponse du serveur affiche le message arrivé depuis, encore non lu
    await within(journal).findByRole('button', { name: 'Messages : 1 non lus' })
  })

  it('journal : rapport (résultats seulement) et notifications de l\'événement, textes choisis par le front', async () => {
    setup({
      report: { away_seconds: 3600, metal: 0, relay_repaired: 0, faults: 0, faults_ended: 0, shed_minutes: 0, storage_full: 0, battery_percent: 100, events_opened: 1, events_succeeded: 1, events_failed: 2 },
      notifications: [
        { id: 1, kind: 'event_opened', priority: 'important', params: [24, 0, 0, 0], at: 1797500500, read: false },
        { id: 2, kind: 'event_succeeded', priority: 'info', params: [1, 0, 0, 0], at: 1797500400, read: false },
        { id: 3, kind: 'event_succeeded', priority: 'info', params: [3, 0, 0, 0], at: 1797500300, read: false },
        { id: 4, kind: 'event_failed', priority: 'important', params: [1, 0, 0, 0], at: 1797500200, read: false },
        { id: 5, kind: 'event_failed', priority: 'important', params: [2, 0, 0, 0], at: 1797500100, read: false },
      ],
    })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const rep = await screen.findByRole('region', { name: 'Pendant votre absence' })
    expect(rep.textContent).toContain('Instabilités énergétiques survenues : 1.')
    expect(rep.textContent).toContain('Instabilités maîtrisées : 1.')
    expect(rep.textContent).toContain('Instabilités non maîtrisées : 2.')
    expect(rep.textContent).not.toMatch(/essai/i) // les essais ne sont pas des résultats
    await user.click(await screen.findByRole('button', { name: /Messages/ }))
    const list = await screen.findByRole('list', { class: 'inbox-list' } as never).catch(() => document.querySelector('.inbox-list') as HTMLElement)
    const text = list.textContent ?? ''
    expect(text).toContain('calibrez la station dans les 24 h')
    expect(text).toContain('maîtrisée au premier essai')
    expect(text).toContain('maîtrisée en 3 essais')
    expect(text).toContain('les essais sont épuisés')
    expect(text).toContain('le délai est dépassé')
    expect(text).not.toContain('Nouveau message de la station.') // aucun type inconnu
  })
})
