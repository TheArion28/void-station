import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { makeMock, type Mock } from './server-mock'

// DEC-085 : signal de panne côté front. Le son est remplacé par un espion (jsdom n'a pas d'AudioContext).
const alarm = vi.fn()

async function loadApp() {
  vi.resetModules()
  alarm.mockClear()
  vi.doMock('../src/audio/ambience', () => ({
    alarm, blip: vi.fn(), startAmbience: vi.fn(), stopAmbience: vi.fn(), setAmbienceStation: vi.fn(),
  }))
  const mod = await import('../src/App')
  return mod.default
}

function setup(patch: Partial<Mock['state']> = {}): Mock {
  const mock = makeMock()
  mock.state.loggedIn = true
  mock.state.relay = 'repaired'
  Object.assign(mock.state, patch)
  vi.stubGlobal('fetch', mock.fetch)
  return mock
}
const nova = () => document.querySelector('aside.nova') as HTMLElement

describe('signal de panne (DEC-085)', () => {
  it('sans panne : ni bandeau, ni pulsation, titre normal, aucun son', async () => {
    setup({ extractor: true })
    const App = await loadApp()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    expect(nova().querySelector('.nova-alert')).toBeNull()
    expect(nova().className).not.toContain('fault')
    expect(document.querySelector('.hud-fault')).toBeNull()
    await waitFor(() => expect(document.title).toBe('VOID STATION'))
    expect(alarm).not.toHaveBeenCalled()
  })

  it('panne deja en cours au chargement : bandeau, pulsation, titre, mais aucun son', async () => {
    setup({ extractor: true, batteryPercent: 20, faultEndsAt: Date.now() + 600 * 1000 })
    const App = await loadApp()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    expect(within(nova()).getByText('Alerte : panne de réacteur')).toBeTruthy()
    expect(nova().className).toContain('fault')
    const pulse = document.querySelector('header.hud .hud-fault') as HTMLElement
    expect(pulse).toBeTruthy()
    expect(pulse.textContent).toContain('Panne')
    await waitFor(() => expect(document.title).toBe('⚠ Panne – VOID STATION'))
    expect(alarm).not.toHaveBeenCalled()
  })

  it('debut de panne pendant la partie : une alerte sonore « fault », une seule', async () => {
    const mock = setup({ extractor: false })
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const btn = await screen.findByRole('button', { name: 'Lancer l’extracteur' })
    await waitFor(() => expect(document.title).toBe('VOID STATION'))
    mock.state.faultEndsAt = Date.now() + 900 * 1000
    await user.click(btn)
    await waitFor(() => expect(within(nova()).getByText('Alerte : panne de réacteur')).toBeTruthy())
    await waitFor(() => expect(alarm).toHaveBeenCalledWith('fault'))
    expect(alarm).toHaveBeenCalledTimes(1)
    expect(document.title).toBe('⚠ Panne – VOID STATION')
  })

  it('fin de panne : le bandeau disparait et le titre revient', async () => {
    setup({ extractor: true, batteryPercent: 20, faultEndsAt: Date.now() + 2000 })
    const App = await loadApp()
    render(<App />)
    await waitFor(() => expect(document.title).toBe('⚠ Panne – VOID STATION'))
    await waitFor(() => expect(nova().querySelector('.nova-alert')).toBeNull(), { timeout: 6000 })
    expect(document.title).toBe('VOID STATION')
    expect(document.querySelector('.hud-fault')).toBeNull()
    expect(alarm).not.toHaveBeenCalled()
  }, 15000)
})
