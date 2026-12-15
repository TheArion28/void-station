import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { makeMock, type Mock } from './server-mock'

async function loadApp() {
  vi.resetModules()
  const mod = await import('../src/App')
  return mod.default
}

/** Station reparee, extracteur lance ou non, connectee. */
function setup(patch: Partial<Mock['state']> = {}): Mock {
  const mock = makeMock()
  mock.state.loggedIn = true
  mock.state.relay = 'repaired'
  Object.assign(mock.state, patch)
  vi.stubGlobal('fetch', mock.fetch)
  return mock
}
const hud = () => within(document.querySelector('header.hud') as HTMLElement)
const nova = () => (document.querySelector('aside.nova') as HTMLElement).textContent ?? ''
const panel = () => within(screen.getByRole('heading', { name: 'Ma station' }).closest('section') as HTMLElement)

describe('energie et pannes de reacteur (0.1b)', () => {
  it('sans panne : batterie, eclairage alimente, aucune alerte', async () => {
    setup({ extractor: true, batteryPercent: 33 })
    const App = await loadApp()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    expect(hud().getByRole('meter', { name: 'Batterie' }).getAttribute('aria-valuenow')).toBe('33')
    expect(hud().getByText('33 %')).toBeTruthy()
    expect(hud().getByText('28 / 30 UP').className).not.toContain('warn')
    expect(hud().getByText('Éclairage').nextElementSibling?.textContent).toBe('Actif')
    expect(hud().queryByText('Panne')).toBeNull()
    expect(panel().queryByText(/Panne de réacteur/)).toBeNull()
    expect(document.querySelector('.hud-value.warn')).toBeNull()
    expect(nova()).toContain('Extracteur en marche')
  })

  it('panne, batterie qui tient : eclairage delesté, extracteur maintenu, decompte, message de N.O.V.A.', async () => {
    setup({ extractor: true, batteryPercent: 20, faultEndsAt: Date.now() + 5400 * 1000 })
    const App = await loadApp()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    expect(hud().getByText('25 / 15 UP').className).toContain('warn') // marge négative : la jauge d'énergie passe en alerte
    expect(hud().getByText('Éclairage').nextElementSibling?.textContent).toBe('Délesté')
    expect(hud().getByText('Panne').nextElementSibling?.textContent).toBe('En cours')
    expect(hud().getByText('Extracteur').nextElementSibling?.textContent).toBe('Actif')
    expect(document.querySelectorAll('.hud-value.warn').length).toBeGreaterThanOrEqual(3)
    expect(panel().getByText(/Panne de réacteur : fin dans/)).toBeTruthy()
    expect(panel().getByText(/ne produit plus que 15 UP/)).toBeTruthy()
    const timers = panel().getAllByRole('timer').map((n) => n.textContent)
    expect(timers.some((x) => /^1:29:5\d$|^1:30:00$/.test(x ?? ''))).toBe(true)
    expect(nova()).toContain('La batterie maintient l’extracteur')
  })

  it('panne, batterie epuisee : extracteur delesté, rien ne se rattrape', async () => {
    setup({ extractor: true, batteryPercent: 0, shed: true, faultEndsAt: Date.now() + 1800 * 1000 })
    const App = await loadApp()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    expect(hud().getByText('Extracteur').nextElementSibling?.textContent).toBe('Délesté')
    expect(hud().getByText('13 / 15 UP').className).not.toContain('warn') // marge positive (+2) : pas d'alerte sur la jauge elle-même
    expect(hud().getByText('Extracteur').nextElementSibling?.className).toContain('warn')
    expect(panel().getByText(/Délesté : l’énergie ne suffit plus/)).toBeTruthy()
    expect(panel().queryByText(/En marche/)).toBeNull()
    expect(nova()).toContain('Aucune extraction ne sera rattrapée')
    expect(hud().getByRole('meter', { name: 'Batterie' }).getAttribute('aria-valuenow')).toBe('0')
  })

  it('panne et extracteur non lance : bouton desactive avec explication', async () => {
    setup({ extractor: false, faultEndsAt: Date.now() + 600 * 1000 })
    const App = await loadApp()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    const btn = screen.getByRole('button', { name: 'Lancer l’extracteur' }) as HTMLButtonElement
    expect(btn.disabled).toBe(true)
    expect(screen.getByText('Impossible de lancer l’extracteur pendant une panne de réacteur.')).toBeTruthy()
    expect(nova()).toContain('ne peut pas démarrer pendant la panne')
  })

  it('panne declenchee entre la lecture et le clic : le refus du serveur est traduit, puis la panne apparait', async () => {
    const mock = setup({ extractor: false })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const btn = await screen.findByRole('button', { name: 'Lancer l’extracteur' })
    expect((btn as HTMLButtonElement).disabled).toBe(false)
    mock.state.faultEndsAt = Date.now() + 900 * 1000 // le jeu active la panne apres la derniere lecture du joueur
    await user.click(btn)
    expect((await screen.findByRole('alert')).textContent).toBe('Le réacteur est en panne : l’extracteur ne peut pas démarrer pendant la panne.')
    await waitFor(() => expect(panel().getByText(/Panne de réacteur : fin dans/)).toBeTruthy())
    expect((screen.getByRole('button', { name: 'Lancer l’extracteur' }) as HTMLButtonElement).disabled).toBe(true)
  })

  it('fin de panne : le decompte se termine, l etat est relu et les alertes disparaissent', async () => {
    setup({ extractor: true, batteryPercent: 20, faultEndsAt: Date.now() + 2000 })
    const App = await loadApp()
    render(<App />)
    await screen.findByText(/Panne de réacteur : fin dans/)
    await waitFor(() => expect(screen.queryByText(/Panne de réacteur : fin dans/)).toBeNull(), { timeout: 6000 })
    expect(hud().getByText('28 / 30 UP').className).not.toContain('warn')
    expect(hud().getByText('Éclairage').nextElementSibling?.textContent).toBe('Actif')
    expect(hud().queryByText('Panne')).toBeNull()
    expect(document.querySelector('.hud-value.warn')).toBeNull()
  }, 15000)

  it('panneau du reacteur : etat degrade, batterie et duree restante', async () => {
    setup({ extractor: true, batteryPercent: 20, faultEndsAt: Date.now() + 5400 * 1000 })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    await user.click(screen.getByRole('button', { name: 'Réacteur' }))
    const holo = await screen.findByRole('region', { name: 'Réacteur' })
    expect(within(holo).getByText('Dégradé')).toBeTruthy()
    expect(within(holo).getByText('Batterie : 20 %')).toBeTruthy()
    expect(within(holo).getByText('Production : 15 UP')).toBeTruthy()
    expect(within(holo).getByText(/Panne : fin dans environ (89|90) min/)).toBeTruthy()
    expect(nova()).toContain('Réacteur dégradé')
  })

  it('panneau de l extracteur delesté', async () => {
    setup({ extractor: true, batteryPercent: 0, shed: true, faultEndsAt: Date.now() + 1800 * 1000 })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    await user.click(screen.getByRole('button', { name: 'Extracteur' }))
    const holo = await screen.findByRole('region', { name: 'Extracteur' })
    expect(within(holo).getByText('Délesté')).toBeTruthy()
    expect(nova()).toContain('L’extracteur est délesté')
  })

  it('relais en panne ET reacteur en panne : le message du relais passe avant (action prioritaire du joueur)', async () => {
    setup({ relay: 'broken', faultEndsAt: Date.now() + 600 * 1000 })
    const App = await loadApp()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    expect(nova()).toContain('le relais de commandement est hors service')
  })

  it('relecture periodique : 60 s au repos, 15 s extracteur en marche ou panne', async () => {
    // Les effets de React s'executent apres l'affichage : on attend que l'intervalle soit enregistre avant de le lire
    const delays = async (patch: Partial<Mock['state']>, expected: number) => {
      const spy = vi.spyOn(window, 'setInterval')
      setup(patch)
      const App = await loadApp()
      const r = render(<App />)
      await screen.findByRole('heading', { name: 'Ma station' })
      const read = () => spy.mock.calls.map((c) => c[1] as number).filter((d) => d >= 5000)
      await waitFor(() => expect(read()).toContain(expected))
      const list = read()
      r.unmount()
      spy.mockRestore()
      return list
    }
    expect(await delays({ extractor: false }, 60000)).not.toContain(15000)
    expect(await delays({ extractor: true }, 15000)).not.toContain(60000)
    expect(await delays({ extractor: false, faultEndsAt: Date.now() + 600 * 1000 }, 15000)).not.toContain(60000)
  })
})
