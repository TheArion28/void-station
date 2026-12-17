import type { EventView, Hint } from '../api/client'
import { t, tf, type StringId } from '../i18n/t'
import Countdown from './Countdown'

const HINT: Record<Hint, StringId> = { low: 'event.hint.low', high: 'event.hint.high', ok: 'event.hint.ok' }

type Props = {
  event: EventView
  metal: number
  revision: number
  busy: boolean
  notice: StringId | null
  onTry: (value: number) => void
  onRefresh: () => void
}

/**
 * Instabilité énergétique (cahier 7.2) : calibration à cible cachée. Dans le panneau de station (aucun bloc flottant).
 * Le front affiche et demande : coût, essais, indices, cible et effet viennent du serveur ; la cible n'arrive qu'après la fin.
 */
export default function Calibration({ event, metal, revision, busy, notice, onTry, onRefresh }: Props) {
  if (event.status !== 'open') {
    const won = event.status === 'succeeded'
    const done: StringId = won ? 'event.done.success' : event.outcome === 'timeout' ? 'event.done.timeout' : 'event.done.attempts'
    return (
      <section className={won ? 'card-event done' : 'card-event failed'} aria-labelledby="event-title" role="status">
        <h3 id="event-title" className="card-sub">{t('event.title')}</h3>
        <p>{tf(done, { target: event.target ?? '?' })}</p>
        {won && event.bonus > 0 && <p>{tf('event.done.bonus', { n: event.bonus })}</p>}
        {event.effect_pending && <p className="card-note">{t('event.pending')}</p>}
      </section>
    )
  }

  const left = Math.max(0, event.attempts_max - event.attempts_used)
  const poor = metal < event.attempt_cost
  const values = Array.from({ length: event.range_max - event.range_min + 1 }, (_, i) => event.range_min + i)
  return (
    <section className="card-event" aria-labelledby="event-title">
      <h3 id="event-title" className="card-sub">{t('event.title')}</h3>
      <p>{t('event.explain')}</p>
      <p className="card-note">{tf('event.stakes', { bonus: event.bonus_max })}</p>
      <p>{t('event.time_left')} <Countdown key={`event-${revision}`} seconds={event.ends_in} onDone={onRefresh} /></p>
      <p className="card-note">{tf('event.cost', { cost: event.attempt_cost, left, max: event.attempts_max })}</p>
      {event.tries.length > 0 && (
        <ol className="event-tries" aria-label={t('event.tries')}>
          {event.tries.map((x, i) => (
            <li key={i}>{tf('event.try', { n: i + 1, value: x.value, hint: t(HINT[x.hint]) })}</li>
          ))}
        </ol>
      )}
      <div className="calib-grid" role="group" aria-label={t('event.group')}>
        {values.map((v) => (
          <button key={v} type="button" className="primary-btn" disabled={busy || poor} aria-label={tf('event.value', { n: v })} onClick={() => onTry(v)}>
            {v}
          </button>
        ))}
      </div>
      {poor && <p className="card-note">{tf('event.need_metal', { cost: event.attempt_cost })}</p>}
      {notice && <p className="card-error" role="alert">{t(notice)}</p>}
    </section>
  )
}
