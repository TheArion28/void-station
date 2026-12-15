import type { StationId } from '../stations/types'

// Frequences (Hz) : OUTPOST grave et brut, CITADEL accord clair et monumental
const PRESETS: Record<StationId, number[]> = {
  outpost: [55, 55.4, 110.3],
  citadel: [73.42, 110, 146.83],
}

const VOLUME = 0.08

let ctx: AudioContext | null = null
let master: GainNode | null = null
let oscs: OscillatorNode[] = []
let station: StationId = 'outpost'
let enabled = false

function build(): void {
  const c = new AudioContext()
  const m = c.createGain()
  m.gain.value = 0
  const filter = c.createBiquadFilter()
  filter.type = 'lowpass'
  filter.frequency.value = 600
  filter.connect(m)
  m.connect(c.destination)
  oscs = PRESETS[station].map((f, i) => {
    const o = c.createOscillator()
    o.type = i === 2 ? 'triangle' : 'sine'
    o.frequency.value = f
    const g = c.createGain()
    g.gain.value = i === 2 ? 0.15 : 0.35
    o.connect(g)
    g.connect(filter)
    o.start()
    return o
  })
  ctx = c
  master = m
}

export function startAmbience(): void {
  if (!ctx) build()
  if (!ctx || !master) return
  enabled = true
  void ctx.resume()
  master.gain.setTargetAtTime(VOLUME, ctx.currentTime, 0.8)
}

export function stopAmbience(): void {
  enabled = false
  if (!ctx || !master) return
  master.gain.setTargetAtTime(0, ctx.currentTime, 0.3)
}

export function setAmbienceStation(next: StationId): void {
  station = next
  if (!ctx) return
  const now = ctx.currentTime
  PRESETS[next].forEach((f, i) => oscs[i]?.frequency.setTargetAtTime(f, now, 1.5))
}

export function blip(): void {
  if (!enabled || !ctx) return
  const now = ctx.currentTime
  const o = ctx.createOscillator()
  const g = ctx.createGain()
  o.type = 'sine'
  o.frequency.value = 880
  g.gain.setValueAtTime(0.0001, now)
  g.gain.exponentialRampToValueAtTime(0.06, now + 0.01)
  g.gain.exponentialRampToValueAtTime(0.0001, now + 0.15)
  o.connect(g)
  g.connect(ctx.destination)
  o.start()
  o.stop(now + 0.16)
}

/**
 * Signal de panne (DEC-085) : deux notes courtes et descendantes, uniquement si le son est activé par le joueur.
 * `fault` : début de la panne. `shed` : la batterie est vide et l'extracteur est délesté (notes plus graves).
 */
export function alarm(kind: 'fault' | 'shed'): void {
  if (!enabled || !ctx) return
  const c = ctx
  const notes = kind === 'fault' ? [660, 440] : [440, 294]
  notes.forEach((f, i) => {
    const at = c.currentTime + i * 0.2
    const o = c.createOscillator()
    const g = c.createGain()
    o.type = 'square'
    o.frequency.value = f
    g.gain.setValueAtTime(0.0001, at)
    g.gain.exponentialRampToValueAtTime(0.05, at + 0.01)
    g.gain.exponentialRampToValueAtTime(0.0001, at + 0.17)
    o.connect(g)
    g.connect(c.destination)
    o.start(at)
    o.stop(at + 0.18)
  })
}
