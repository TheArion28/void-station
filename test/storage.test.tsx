import { describe, expect, it, vi } from 'vitest'
import { act, render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { makeMock, type Mock } from './server-mock'
import { itemText, reportLines } from '../src/ui/journalText'

// 0.2-7 : niveaux du stock. Le serveur donne le niveau, le prochain palier, le coût et la durée ; le client affiche et demande
// (POST sans corps). Payer demande un second clic. Les textes du journal sont choisis par le front à partir d'entiers.

async function loadApp() {
  vi.resetModules()
  const mod = await import('../src/App')
  return mod.default
}

function setup(patch: Partial<Mock['state']> = {}) {
  const mock = makeMock()
  Object.assign(mock.state, { loggedIn: true, csrf: 'csrf-2', metal: 200, relay: 'repaired', storage: { tier: 1, worksTier: null, worksLeft: 0 } }, patch)
  vi.stubGlobal('fetch', mock.fetch)
  return mock
}

// Le bloc est remonté à chaque réponse du serveur (key = révision) : on le relit à chaque fois, jamais une référence gardée
const blk = () => within(screen.getByRole('heading', { name: 'Stock' }).closest('section') as HTMLElement)
async function stockBlock() {
  const App = await loadApp()
  render(<App />)
  await screen.findByRole('heading', { name: 'Stock' })
  return blk()
}

describe('stock (0.2-7)', () => {
  it('niveau 1 : palier suivant tel que le serveur le donne ; second clic ; requête sans corps ; travaux et compte à rebours', async () => {
    const mock = setup()
    const box = await stockBlock()
    const user = userEvent.setup()
    expect(box.getByText('Niveau 1 sur 4')).toBeTruthy()
    expect(box.getByText('Niveau 2 : capacité 400 métal, pour 150 métal et 30 min de travaux.')).toBeTruthy()

    await user.click(box.getByRole('button', { name: 'Agrandir le stock (150 métal)' }))
    // Premier clic : rien n'est envoyé, la confirmation s'arme
    expect(mock.state.calls.filter((c) => c === 'POST /api/station/storage')).toEqual([])
    expect(box.getByRole('button', { name: 'Confirmer : payer 150 métal' })).toBeTruthy()
    await user.click(box.getByRole('button', { name: 'Annuler' }))
    expect(box.getByRole('button', { name: 'Agrandir le stock (150 métal)' })).toBeTruthy()

    await user.click(box.getByRole('button', { name: 'Agrandir le stock (150 métal)' }))
    await user.click(box.getByRole('button', { name: 'Confirmer : payer 150 métal' }))
    await waitFor(() => expect(blk().getByText(/Travaux vers le niveau 2 \(capacité 400\)/)).toBeTruthy())
    expect(mock.state.calls.filter((c) => c === 'POST /api/station/storage')).toHaveLength(1)
    // Aucun coût, niveau ni durée ne part au serveur
    expect(mock.state.storageBodies).toEqual([{}])
    expect(blk().getByRole('timer').textContent).toBe('30:00')
    expect(blk().getByText('La capacité change à la fin des travaux.')).toBeTruthy()
    expect(blk().queryByRole('button', { name: /Agrandir le stock/ })).toBeNull()
    // Le métal affiché est celui du serveur (200 - 150), la capacité reste 200 pendant les travaux
    expect(screen.getAllByText('50 / 200').length).toBeGreaterThan(0)
  })

  it('pas assez de métal : bouton désactivé et expliqué', async () => {
    setup({ metal: 149 })
    const box = await stockBlock()
    expect((box.getByRole('button', { name: 'Agrandir le stock (150 métal)' }) as HTMLButtonElement).disabled).toBe(true)
    expect(box.getByText('Pas assez de métal pour agrandir le stock.')).toBeTruthy()
  })

  it('relais pas réparé : aucun bouton, explication', async () => {
    setup({ relay: 'broken' })
    const box = await stockBlock()
    expect(box.queryByRole('button', { name: /Agrandir le stock/ })).toBeNull()
    expect(box.getByText('Réparez le relais pour agrandir le stock.')).toBeTruthy()
  })

  it('niveau maximal : aucun bouton ; refus du serveur traduit (storage_max)', async () => {
    setup({ storage: { tier: 4, worksTier: null, worksLeft: 0 }, metal: 900 })
    const box = await stockBlock()
    expect(box.getByText('Niveau 4 sur 4')).toBeTruthy()
    expect(box.getByText('Niveau maximal atteint.')).toBeTruthy()
    expect(box.queryByRole('button', { name: /Agrandir le stock/ })).toBeNull()
    expect(screen.getAllByText('900 / 1000').length).toBeGreaterThan(0)
  })

  it('le serveur refuse (solde changé entre-temps) : message traduit, état relu', async () => {
    const mock = setup()
    const box = await stockBlock()
    const user = userEvent.setup()
    await user.click(box.getByRole('button', { name: 'Agrandir le stock (150 métal)' }))
    mock.state.metal = 100 // dépensé ailleurs (autre onglet) avant le second clic
    await user.click(box.getByRole('button', { name: 'Confirmer : payer 150 métal' }))
    expect((await screen.findByRole('alert')).textContent).toContain('Pas assez de métal.')
    await waitFor(() => expect(screen.getAllByText('100 / 200').length).toBeGreaterThan(0))
  })

  it('fin des travaux : le compte à rebours relit la station, nouveau niveau et nouvelle capacité', async () => {
    const mock = setup({ storage: { tier: 1, worksTier: 2, worksLeft: 2 }, metal: 50 })
    const box = await stockBlock()
    expect(box.getByRole('timer').textContent).toBe('0:02')
    mock.state.storage = { tier: 2, worksTier: null, worksLeft: 0 }
    await act(async () => { await new Promise((r) => setTimeout(r, 2300)) })
    await waitFor(() => expect(blk().getByText('Niveau 2 sur 4')).toBeTruthy())
    expect(blk().getByText('Niveau 3 : capacité 700 métal, pour 350 métal et 2 h 00 de travaux.')).toBeTruthy()
    expect(screen.getAllByText('50 / 400').length).toBeGreaterThan(0)
  }, 10000)

  it('sans bloc « storage » (serveur antérieur) : rien ne s’affiche', async () => {
    setup({ storage: undefined })
    const App = await loadApp()
    render(<App />)
    expect(await screen.findByRole('heading', { name: 'Ma station' })).toBeTruthy()
    expect(screen.queryByRole('heading', { name: 'Stock' })).toBeNull()
  })

  it('journal : notification de fin de travaux et ligne du rapport de retour, à partir des entiers du serveur', () => {
    expect(itemText({ id: 1, kind: 'storage_upgraded', priority: 'info', params: [3, 700, 0, 0], at: 1, read: false }))
      .toBe('Travaux terminés : stock au niveau 3, capacité 700 métal.')
    const base = { away_seconds: 7200, metal: 0, relay_repaired: 0, faults: 0, faults_ended: 0, shed_minutes: 0, storage_full: 0, battery_percent: 50 }
    expect(reportLines({ ...base, storage_upgraded: 1 })).toContain('Travaux du stock terminés : la capacité a augmenté.')
    expect(reportLines(base).join(' ')).not.toContain('Travaux du stock')
  })
})
