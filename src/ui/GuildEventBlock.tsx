import { useState } from 'react'
import { api, type ApiResult, type GuildEventView, type GuildView } from '../api/client'
import { t, tf } from '../i18n/t'

type Props = {
  event: GuildEventView
  stock: number
  canInstall: boolean
  busy: boolean
  act: (call: () => Promise<ApiResult<GuildView>>) => Promise<boolean>
}

function left(s: number): string {
  const d = Math.floor(s / 86400)
  const h = Math.floor((s % 86400) / 3600)
  return d > 0 ? tf('gev.left', { d, h }) : tf('gev.left.hours', { h, m: Math.floor((s % 3600) / 60) })
}

/**
 * Restauration du réacteur (0.2-3), dans le panneau de la station de guilde. L'objectif vient du serveur (figé à l'ouverture) ;
 * les boutons ne font que demander. L'installation consomme le métal de la guilde : second clic de confirmation.
 */
export default function GuildEventBlock({ event: e, stock, canInstall, busy, act }: Props) {
  const [armed, setArmed] = useState(false)
  const unlocks = e.unlocks.length > 0 && (
    <>
      <h4 className="guild-h">{t('gev.unlocks')}</h4>
      <ul className="guild-list" aria-label={t('gev.unlocks')}>
        {e.unlocks.map((u) => <li key={u}>{t(u === 'emblem_reactor' ? 'gev.unlock.emblem_reactor' : 'gev.unlock.storage_bonus')}</li>)}
      </ul>
    </>
  )
  if (e.status !== 'open') {
    return (
      <section aria-label={t('gev.title')}>
        {e.status !== null && <h3 className="card-sub">{t('gev.title')}</h3>}
        {e.status === 'succeeded' && <p className="card-ok">{t('gev.succeeded')}</p>}
        {e.status === 'failed' && <p className="card-note">{t('gev.failed')}</p>}
        {unlocks}
      </section>
    )
  }
  const target = e.metal_target ?? 0
  const aTarget = e.analyses_target ?? 1
  const done = e.analyses_done ?? 0
  const ready = done >= aTarget && stock >= target
  const pct = (n: number, m: number) => `${Math.min(100, Math.round((n / Math.max(1, m)) * 100))}%`
  return (
    <section aria-label={t('gev.title')}>
      <h3 className="card-sub">{t('gev.title')}</h3>
      <p className="card-note">{tf('gev.goal', { n: e.active_snapshot ?? 0 })}</p>
      <dl className="stats">
        <dt>{t('gev.metal')}</dt>
        <dd>
          <div className="meter" role="meter" aria-label={t('gev.metal')} aria-valuemin={0} aria-valuemax={target} aria-valuenow={Math.min(stock, target)}>
            <div className="meter-fill" style={{ width: pct(stock, target) }} />
          </div>
          <span>{tf('gev.metal.value', { n: Math.min(stock, target), target })}</span>
        </dd>
        <dt>{t('gev.analyses')}</dt>
        <dd>{tf('gev.analyses.value', { n: done, target: aTarget })}</dd>
      </dl>
      <p className="card-note">{left(e.expires_in ?? 0)}</p>
      {e.my_analysis ? (
        <p className="card-note">{t('gev.analyzed')}</p>
      ) : (
        <button type="button" className="small-btn" disabled={busy} onClick={() => void act(() => api.guildAnalyze())}>{t('gev.analyze')}</button>
      )}
      {canInstall ? (
        <>
          <button
            type="button"
            className="primary-btn"
            disabled={busy || !ready}
            onClick={() => {
              if (!armed) {
                setArmed(true)
                return
              }
              setArmed(false)
              void act(() => api.guildInstall())
            }}
          >
            {armed ? tf('gev.install.confirm', { n: target }) : tf('gev.install', { n: target })}
          </button>
          {!ready && <p className="card-note">{t('gev.install.wait')}</p>}
        </>
      ) : (
        <p className="card-note">{t('gev.install.role')}</p>
      )}
      {unlocks}
    </section>
  )
}
