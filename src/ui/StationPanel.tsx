import type { ReactNode } from 'react'
import type { StationState } from '../api/client'
import { t, tf, type StringId } from '../i18n/t'
import Countdown from './Countdown'
import StorageBlock from './StorageBlock'

type Props = {
  username: string | null
  state: StationState
  revision: number
  busy: boolean
  notice: StringId | null
  onRepair: () => void
  onExtract: () => void
  // 0.2-7 : agrandir le stock (optionnel : écrans sans bloc Stock)
  onStorage?: () => void
  onRefresh: () => void
  onLogout: () => void
  // Journal du joueur (0.1b-8B) : rapport de retour en tête, notifications en bas. Ils vivent DANS ce panneau, donc dans
  // la grille de layout.css sur petit écran : aucun nouveau bloc ne peut chevaucher le HUD ni N.O.V.A.
  report?: ReactNode
  // Événement d'instabilité (0.1b-8C) : calibration DANS ce panneau, pour la même raison (grille de layout.css, aucun chevauchement)
  event?: ReactNode
  children?: ReactNode
}

const RELAY: Record<StationState['relay']['state'], StringId> = {
  broken: 'relay.broken',
  repairing: 'relay.repairing',
  repaired: 'relay.repaired',
}

/** Station du joueur : métal, énergie, relais, extracteur. Les boutons ne font que demander : le serveur décide. */
export default function StationPanel({ username, state, revision, busy, notice, onRepair, onExtract, onStorage, onRefresh, onLogout, report, event, children }: Props) {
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

      {event}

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

      {state.storage && onStorage && (
        <StorageBlock
          key={`storage-${revision}`}
          storage={state.storage}
          metal={state.metal}
          relayRepaired={state.relay.state === 'repaired'}
          busy={busy}
          revision={revision}
          onUpgrade={onStorage}
          onRefresh={onRefresh}
        />
      )}

      {notice && <p className="card-error" role="alert">{t(notice)}</p>}

      {children}

      <button type="button" className="link-btn" onClick={onLogout}>{t('auth.logout')}</button>
    </section>
  )
}
