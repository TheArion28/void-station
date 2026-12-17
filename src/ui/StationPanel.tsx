import { useEffect, useState, type ReactNode } from 'react'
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
  // Journal du joueur (0.1b-8B) : rapport de retour en tête, notifications en bas. Ils vivent DANS ce panneau, donc dans
  // la grille de layout.css sur petit écran : aucun nouveau bloc ne peut chevaucher le HUD ni N.O.V.A.
  report?: ReactNode
  children?: ReactNode
}

const RELAY: Record<StationState['relay']['state'], StringId> = {
  broken: 'relay.broken',
  repairing: 'relay.repairing',
  repaired: 'relay.repaired',
}

/** m:ss, ou h:mm:ss au-delà d'une heure (les pannes durent jusqu'à 3 h). */
function clock(total: number): string {
  const s = Math.max(0, Math.floor(total))
  const h = Math.floor(s / 3600)
  const m = Math.floor((s % 3600) / 60)
  const sec = String(s % 60).padStart(2, '0')
  return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${sec}` : `${m}:${sec}`
}

/** Compte à rebours local. Remonté à chaque nouvelle réponse du serveur (key), qui reste l'autorité. */
function Countdown({ seconds, onDone }: { seconds: number; onDone: () => void }) {
  const [elapsed, setElapsed] = useState(0)
  useEffect(() => {
    const id = window.setInterval(() => setElapsed((e) => e + 1), 1000)
    return () => window.clearInterval(id)
  }, [])
  useEffect(() => {
    // seconds > 0 : un décompte à zéro dès le départ ne doit jamais relancer une relecture en boucle
    if (seconds > 0 && elapsed === seconds) onDone()
  }, [elapsed, seconds, onDone])
  return <span role="timer">{clock(Math.max(0, seconds - elapsed))}</span>
}

/** Station du joueur : métal, énergie, relais, extracteur. Les boutons ne font que demander : le serveur décide. */
export default function StationPanel({ username, state, revision, busy, notice, onRepair, onExtract, onRefresh, onLogout, report, children }: Props) {
  const { energy, extractor } = state
  const fault = energy.fault.ongoing
  const repairing = state.relay.state === 'repairing'
  const poor = state.relay.state === 'broken' && state.metal < state.relay.cost
  const canRepair = state.relay.state === 'broken' && !busy && !poor
  const canExtract = state.relay.state === 'repaired' && !extractor.active && !busy && !fault
  const pct = Math.round((state.metal / Math.max(1, state.capacity)) * 100)

  return (
    <section className="side card" aria-labelledby="station-title">
      <h2 id="station-title" className="card-title">{t('station.title')}</h2>
      {username && <p className="card-note">{tf('station.commander', { name: username })}</p>}
      {report}

      <dl className="stats">
        <dt>{t('station.metal')}</dt>
        <dd>
          <div className="meter" role="meter" aria-label={t('station.metal')} aria-valuemin={0} aria-valuemax={state.capacity} aria-valuenow={state.metal}>
            <div className="meter-fill" style={{ width: `${pct}%` }} />
          </div>
          <span>{state.metal} / {state.capacity}</span>
        </dd>
        <dt>{t('station.energy')}</dt>
        <dd>{tf('station.energy.value', { demand: energy.demand, production: energy.production })}</dd>
        <dt>{t('station.battery')}</dt>
        <dd>
          <div className="meter" role="meter" aria-label={t('station.battery')} aria-valuemin={0} aria-valuemax={100} aria-valuenow={energy.battery.percent}>
            <div className={fault ? 'meter-fill warn' : 'meter-fill'} style={{ width: `${energy.battery.percent}%` }} />
          </div>
          <span>{tf('station.battery.value', { n: energy.battery.percent })}</span>
        </dd>
        <dt>{t('station.lighting')}</dt>
        <dd>{t(energy.lighting ? 'state.active' : 'state.shed')}</dd>
        <dt>{t('station.relay')}</dt>
        <dd>{t(RELAY[state.relay.state])}</dd>
      </dl>

      {fault && (
        <div className="card-warn" role="status">
          <p>{tf('station.fault.explain', { n: energy.production })}</p>
          <p>{t('station.fault.active')} <Countdown key={`fault-${revision}`} seconds={energy.fault.ends_in} onDone={onRefresh} /></p>
        </div>
      )}

      {state.relay.state === 'broken' && (
        <button type="button" className="primary-btn" disabled={!canRepair} onClick={onRepair}>
          {tf('station.repair', { cost: state.relay.cost })}
        </button>
      )}
      {poor && <p className="card-note">{t('station.need_metal')}</p>}
      {repairing && (
        <p className="card-ok">
          {t('station.repairing')} <Countdown key={`repair-${revision}`} seconds={state.relay.seconds_left} onDone={onRefresh} />
        </p>
      )}

      <h3 className="card-sub">{t('station.extractor')}</h3>
      {state.relay.state !== 'repaired' && <p className="card-note">{t('station.extractor.locked')}</p>}
      {state.relay.state === 'repaired' && !extractor.active && (
        <>
          <button type="button" className="primary-btn" disabled={!canExtract} onClick={onExtract}>
            {t('station.extract')}
          </button>
          {fault && <p className="card-note">{t('station.extractor.blocked')}</p>}
        </>
      )}
      {extractor.active && extractor.shed && <p className="card-warn" role="status">{t('station.extractor.shed')}</p>}
      {extractor.active && !extractor.shed && !extractor.full && (
        <p className="card-ok" role="status">{tf('station.extractor.running', { n: extractor.rate_per_min })}</p>
      )}
      {extractor.active && !extractor.shed && extractor.full && <p className="card-note" role="status">{t('station.extractor.full')}</p>}

      {notice && <p className="card-error" role="alert">{t(notice)}</p>}

      {children}

      <button type="button" className="link-btn" onClick={onLogout}>{t('auth.logout')}</button>
    </section>
  )
}
