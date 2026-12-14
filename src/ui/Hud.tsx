import type { StationState } from '../api/client'
import { t, tf } from '../i18n/t'
import type { StringId } from '../i18n/t'
import type { StationId } from '../stations/types'

type GaugeProps = { label: string; pct: number; text: string }

function Gauge({ label, pct, text }: GaugeProps) {
  const v = Math.max(0, Math.min(100, Math.round(pct)))
  return (
    <div className="hud-item">
      <span className="hud-label">{label}</span>
      <div className="hud-bar" role="meter" aria-label={label} aria-valuemin={0} aria-valuemax={100} aria-valuenow={v}>
        <div className="hud-fill" style={{ width: `${v}%` }} />
      </div>
      <span className="hud-value">{text}</span>
    </div>
  )
}

function Item({ label, value }: { label: string; value: string }) {
  return (
    <div className="hud-item">
      <span className="hud-label">{label}</span>
      <span className="hud-value ok">{value}</span>
    </div>
  )
}

const RELAY: Record<StationState['relay']['state'], StringId> = {
  broken: 'relay.broken',
  repairing: 'relay.repairing',
  repaired: 'relay.repaired',
}

/** `game` : état réel de la station du joueur (OUTPOST connecté). Sinon, valeurs de démonstration. */
export default function Hud({ station, game }: { station: StationId; game: StationState | null }) {
  const title = t(station === 'citadel' ? 'hud.station.citadel' : 'hud.station.outpost')

  if (game) {
    const { energy, extractor, relay } = game
    const extractorText: StringId = extractor.active ? (extractor.full ? 'state.full' : 'state.active') : 'state.off'
    return (
      <header className="hud">
        <div className="hud-title">{title}</div>
        <div className="hud-row">
          <Gauge label={t('hud.metal')} pct={(game.metal / Math.max(1, game.capacity)) * 100} text={`${game.metal} / ${game.capacity}`} />
          <Gauge
            label={t('hud.energy')}
            pct={(energy.demand / Math.max(1, energy.production)) * 100}
            text={tf('station.energy.value', { demand: energy.demand, production: energy.production })}
          />
          <Item label={t('hud.relay')} value={t(RELAY[relay.state])} />
          <Item label={t('hud.extractor')} value={t(extractorText)} />
        </div>
      </header>
    )
  }

  return (
    <header className="hud">
      <div className="hud-title">{title}</div>
      <div className="hud-row">
        <Gauge label={t('hud.energy')} pct={100} text="100 %" />
        <Gauge label={t('hud.battery')} pct={100} text="100 %" />
        <Item label={t(station === 'citadel' ? 'hud.dock' : 'hud.extractor')} value={t(station === 'citadel' ? 'state.free' : 'state.active')} />
        <Item label={t('hud.lighting')} value={t('state.nominal')} />
      </div>
    </header>
  )
}
