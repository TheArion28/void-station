import { describe, it, expect } from 'vitest'
import { gameMessage } from '../src/ui/novaMessage'
import type { StationState } from '../src/api/client'

function state(o: { active?: boolean; shed?: boolean; lighting?: boolean }): StationState {
  return {
    metal: 200,
    capacity: 200,
    relay: { state: 'repaired', seconds_left: 0, cost: 0 },
    extractor: { active: o.active ?? true, rate_per_min: 1, full: false, pending: 0, shed: o.shed ?? false },
    energy: {
      production: 15,
      demand: 16,
      margin: -1,
      lighting: o.lighting ?? true,
      battery: { stored: 100, max: 100, percent: 100 },
      fault: { ongoing: true, ends_in: 5400 },
    },
  }
}

describe('N.O.V.A. pendant une panne', () => {
  it('extracteur arrete : message idle', () => {
    expect(gameMessage(state({ active: false }))).toBe('nova.game.fault.idle')
  })
  it('batterie qui compense, eclairage actif : message battery', () => {
    expect(gameMessage(state({}))).toBe('nova.game.fault.battery')
  })
  it('eclairage deleste : message lighting', () => {
    expect(gameMessage(state({ lighting: false }))).toBe('nova.game.fault.lighting')
  })
  it('extracteur deleste : message shed', () => {
    expect(gameMessage(state({ shed: true, lighting: false }))).toBe('nova.game.fault.shed')
  })
})