import type { StationState } from '../api/client'
import { t, tf } from '../i18n/t'
import type { StringId } from '../i18n/t'
import type { StationId } from '../stations/types'

type Tone = 'ok' | 'warn'
type GaugeProps = { label: string; pct: number; text: string; tone?: Tone }

function Gauge({ label, pct, text, tone = 'ok' }: GaugeProps) {
  const v = Math.max(0, Math.min(100, Math.round(pct)))
  return (
    <div className="hud-item">
      <span className="hud-label">{label}</span>
      <div className="hud-bar" role="meter" aria-label={label} aria-valuemin={0} aria-valuemax={100} aria-valuenow={v}>
        <div className={tone === 'warn' ? 'hud-fill warn' : 'hud-fill'} style={{ width: `${v}%` }} />
      </div>
      <span className={tone === 'warn' ? 'hud-value warn' : 'hud-value'}>{text}</span>
    </div>
  )
}

function Item({ label, value, tone = 'ok', pulse = false }: { label: string; value: string; tone?: Tone; pulse?: boolean }) {
  return (
    <div className={pulse ? 'hud-item hud-fault' : 'hud-item'}>
      <span className="hud-label">{label}</span>
      <span className={tone === 'warn' ? 'hud-value warn' : 'hud-value ok'}>{value}</span>
    </div>
  )
}

const RELAY: Record<StationState['relay']['state'], StringId> = {
  broken: 'relay.broken',
  repairing: 'relay.repairing',
  repaired: 'relay.repaired',
}

/** Station de guilde d'un membre (0.2-2) : valeurs réelles de la guilde, jamais celles du joueur. */
export type CitadelHud = { name: string; metal: number; capacity: number; members: number; max: number }

/**
 * `game` : état réel de la station du joueur (OUTPOST connecté). Sinon, valeurs de démonstration.
 * Sur la station de guilde : les valeurs de la guilde pour un membre, sinon un simple « Aperçu » SANS chiffres inventés
 * (0.2-2 : plus aucune valeur de démonstration qui pourrait passer pour un stock réel).
 */
export default function Hud({ station, game, citadel = null }: { station: StationId; game: StationState | null; citadel?: CitadelHud | null }) {
  const title = t(station === 'citadel' ? 'hud.station.citadel' : 'hud.station.outpost')

  if (station === 'citadel') {
    return (
      <header className="hud">
        <div className="hud-title">{citadel ? `${title} · ${citadel.name}` : title}</div>
        <div className="hud-row">
          {citadel ? (
            <>
              <Gauge label={t('hud.guild.metal')} pct={(citadel.metal / Math.max(1, citadel.capacity)) * 100} text={`${citadel.metal} / ${citadel.capacity}`} />
              <Item label={t('hud.guild.members')} value={`${citadel.members} / ${citadel.max}`} />
            </>
          ) : (
            <Item label={t('hud.station.citadel')} value={t('hud.preview')} />
          )}
        </div>
      </header>
    )
  }

  if (game) {
    const { energy, extractor, relay } = game
    const fault = energy.fault.ongoing
    const extractorText: StringId = !extractor.active
      ? 'state.off'
      : extractor.shed
        ? 'state.shed'
        : extractor.full
          ? 'state.full'
          : 'state.active'
    return (
      <header className="hud">
        <div className="hud-title">{title}</div>
        <div className="hud-row">
          <Gauge label={t('hud.metal')} pct={(game.metal / Math.max(1, game.capacity)) * 100} text={`${game.metal} / ${game.capacity}`} />
          <Gauge
            label={t('hud.energy')}
            pct={(energy.demand / Math.max(1, energy.production)) * 100}
            text={tf('station.energy.value', { demand: energy.demand, production: energy.production })}
            tone={energy.margin < 0 ? 'warn' : 'ok'}
          />
          <Gauge
            label={t('hud.battery')}
            pct={energy.battery.percent}
            text={tf('station.battery.value', { n: energy.battery.percent })}
            tone={fault ? 'warn' : 'ok'}
          />
          <Item label={t('hud.lighting')} value={t(energy.lighting ? 'state.active' : 'state.shed')} tone={energy.lighting ? 'ok' : 'warn'} />
          <Item label={t('hud.relay')} value={t(RELAY[relay.state])} />
          <Item label={t('hud.extractor')} value={t(extractorText)} tone={extractor.shed ? 'warn' : 'ok'} />
          {/* DEC-085 : l'indicateur pulse 3 fois à son apparition, puis reste orange (aucune animation si mouvement réduit) */}
          {fault && <Item label={t('hud.fault')} value={t('state.ongoing')} tone="warn" pulse />}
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
        <Item label={t('hud.extractor')} value={t('state.active')} />
        <Item label={t('hud.lighting')} value={t('state.nominal')} />
      </div>
    </header>
  )
}
