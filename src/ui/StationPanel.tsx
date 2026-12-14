import { useEffect, useState } from 'react'
import type { StationState } from '../api/client'
import { t, tf, type StringId } from '../i18n/t'

type Props = {
  username: string | null
  state: StationState
  revision: number
  busy: boolean
  notice: StringId | null
  onRepair: () => void
  onExtract: () => void
  onRefresh: () => void
  onLogout: () => void
}

const RELAY: Record<StationState['relay']['state'], StringId> = {
  broken: 'relay.broken',
  repairing: 'relay.repairing',
  repaired: 'relay.repaired',
}

function mmss(total: number): string {
  return `${Math.floor(total / 60)}:${String(total % 60).padStart(2, '0')}`
}

/** Compte à rebours local. Remonté à chaque nouvelle réponse du serveur (key), qui reste l'autorité. */
function Countdown({ seconds, onDone }: { seconds: number; onDone: () => void }) {
  const [elapsed, setElapsed] = useState(0)
  useEffect(() => {
    const id = window.setInterval(() => setElapsed((e) => e + 1), 1000)
    return () => window.clearInterval(id)
  }, [])
  useEffect(() => {
    if (elapsed === seconds) onDone()
  }, [elapsed, seconds, onDone])
  return <span role="timer">{mmss(Math.max(0, seconds - elapsed))}</span>
}

/** Station du joueur : métal, relais, extracteur. Les boutons ne font que demander : le serveur décide. */
export default function StationPanel({ username, state, revision, busy, notice, onRepair, onExtract, onRefresh, onLogout }: Props) {
  const repairing = state.relay.state === 'repairing'
  const poor = state.relay.state === 'broken' && state.metal < state.relay.cost
  const canRepair = state.relay.state === 'broken' && !busy && !poor
  const canExtract = state.relay.state === 'repaired' && !state.extractor.active && !busy
  const pct = Math.round((state.metal / Math.max(1, state.capacity)) * 100)

  return (
    <section className="side card" aria-labelledby="station-title">
      <h2 id="station-title" className="card-title">{t('station.title')}</h2>
      {username && <p className="card-note">{tf('station.commander', { name: username })}</p>}

      <dl className="stats">
        <dt>{t('station.metal')}</dt>
        <dd>
          <div className="meter" role="meter" aria-label={t('station.metal')} aria-valuemin={0} aria-valuemax={state.capacity} aria-valuenow={state.metal}>
            <div className="meter-fill" style={{ width: `${pct}%` }} />
          </div>
          <span>{state.metal} / {state.capacity}</span>
        </dd>
        <dt>{t('station.energy')}</dt>
        <dd>{tf('station.energy.value', { demand: state.energy.demand, production: state.energy.production })}</dd>
        <dt>{t('station.relay')}</dt>
        <dd>{t(RELAY[state.relay.state])}</dd>
      </dl>

      {state.relay.state === 'broken' && (
        <button type="button" className="primary-btn" disabled={!canRepair} onClick={onRepair}>
          {tf('station.repair', { cost: state.relay.cost })}
        </button>
      )}
      {poor && <p className="card-note">{t('station.need_metal')}</p>}
      {repairing && (
        <p className="card-ok">
          {t('station.repairing')} <Countdown key={revision} seconds={state.relay.seconds_left} onDone={onRefresh} />
        </p>
      )}

      <h3 className="card-sub">{t('station.extractor')}</h3>
      {state.relay.state !== 'repaired' && <p className="card-note">{t('station.extractor.locked')}</p>}
      {state.relay.state === 'repaired' && !state.extractor.active && (
        <button type="button" className="primary-btn" disabled={!canExtract} onClick={onExtract}>
          {t('station.extract')}
        </button>
      )}
      {state.extractor.active && !state.extractor.full && (
        <p className="card-ok" role="status">{tf('station.extractor.running', { n: state.extractor.rate_per_min })}</p>
      )}
      {state.extractor.active && state.extractor.full && <p className="card-note" role="status">{t('station.extractor.full')}</p>}

      {notice && <p className="card-error" role="alert">{t(notice)}</p>}

      <button type="button" className="link-btn" onClick={onLogout}>{t('auth.logout')}</button>
    </section>
  )
}
