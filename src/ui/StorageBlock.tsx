import { useState } from 'react'
import type { StorageState } from '../api/client'
import { t, tf } from '../i18n/t'
import Countdown from './Countdown'
import { awayText } from './journalText'

type Props = {
  storage: StorageState
  metal: number
  relayRepaired: boolean
  busy: boolean
  revision: number
  onUpgrade: () => void
  onRefresh: () => void
}

/**
 * Niveaux du stock (0.2-7). Le serveur donne le niveau, le prochain palier, le coût et la durée ; le client ne fait qu'afficher et
 * demander (POST sans corps). Payer consomme du métal : second clic de confirmation. Pendant les travaux, compte à rebours local
 * remonté à chaque réponse du serveur, qui reste l'autorité (relecture à la fin). Le parent remonte ce bloc à chaque réponse
 * (key = révision) : une confirmation armée ne survit jamais à un nouvel état (le prix ou le solde ont pu changer).
 */
export default function StorageBlock({ storage, metal, relayRepaired, busy, revision, onUpgrade, onRefresh }: Props) {
  const [armed, setArmed] = useState(false)
  const cost = storage.upgrade_cost

  let body
  if (storage.works_tier !== null) {
    body = (
      <>
        <p className="card-ok" role="status">
          {tf('storage.works', { n: storage.works_tier, cap: storage.works_capacity ?? 0 })}{' '}
          <Countdown key={`storage-${revision}`} seconds={storage.works_left} onDone={onRefresh} />
        </p>
        <p className="card-note">{t('storage.works.note')}</p>
      </>
    )
  } else if (storage.next_tier === null || cost === null) {
    body = <p className="card-note">{t('storage.max')}</p>
  } else {
    const poor = metal < cost
    body = (
      <>
        <p className="card-note">
          {tf('storage.next', { n: storage.next_tier, cap: storage.next_capacity ?? 0, cost, d: awayText(storage.upgrade_seconds ?? 0) })}
        </p>
        {!relayRepaired ? (
          <p className="card-note">{t('storage.locked')}</p>
        ) : (
          <>
            <button
              type="button"
              className="primary-btn"
              disabled={busy || poor}
              onClick={() => {
                if (!armed) {
                  setArmed(true)
                  return
                }
                setArmed(false)
                onUpgrade()
              }}
            >
              {armed ? tf('storage.confirm', { cost }) : tf('storage.upgrade', { cost })}
            </button>
            {armed && (
              <button type="button" className="link-btn" onClick={() => setArmed(false)}>{t('storage.cancel')}</button>
            )}
            {poor && <p className="card-note">{t('storage.poor')}</p>}
          </>
        )}
      </>
    )
  }

  return (
    <section aria-labelledby="storage-title">
      <h3 id="storage-title" className="card-sub">{t('storage.title')}</h3>
      <p className="card-note">{tf('storage.level', { n: storage.tier, max: storage.tier_max })}</p>
      {body}
    </section>
  )
}
