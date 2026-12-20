import { useState, type FormEvent } from 'react'
import { api, type ApiResult, type GuildView, type StationState } from '../api/client'
import { t, tf, type StringId } from '../i18n/t'
import GuildEventBlock from './GuildEventBlock'
import Emblem from './Emblem'

type Props = {
  view: GuildView | null
  station: StationState | null
  busy: boolean
  notice: StringId | null
  act: (call: () => Promise<ApiResult<GuildView>>) => Promise<boolean>
  onBack: () => void
}

/** Identifiant de requête du don : rejouer la même requête (double clic, réseau) ne donne pas deux fois. */
function newDonationId(): string {
  const c = globalThis.crypto
  if (c && typeof c.randomUUID === 'function') return c.randomUUID()
  const b = new Uint8Array(16)
  c.getRandomValues(b)
  return Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('')
}

/**
 * Station de guilde (0.2-2), à la place du panneau de la station du joueur quand on regarde la CITADEL. Le stock de la guilde et
 * celui du joueur sont toujours affichés séparément (cahier V1.5 3.3 : aucun mélange de stocks). Un don demande un second clic qui
 * redit la quantité et sa provenance. Le serveur décide du plafond, de la capacité et du solde ; l'identifiant de requête est tiré
 * au premier clic et réutilisé tel quel si la requête est relancée.
 */
export default function CitadelPanel({ view, station, busy, notice, act, onBack }: Props) {
  const g = view?.guild ?? null
  const c = view?.citadel ?? null
  const [amount, setAmount] = useState('')
  const [pending, setPending] = useState<{ n: number; id: string } | null>(null)
  // 0.2-6 : quantité du dernier don accepté, pour un message précis (« Don enregistré : N métal. ») au lieu de « C'est fait. »
  const [gift, setGift] = useState<number | null>(null)
  // Toute autre action (analyse, installation) efface ce souvenir : son message reste le message générique
  const actOther: Props['act'] = (call) => {
    setGift(null)
    return act(call)
  }

  if (!g || !c) {
    return (
      <section className="side card" aria-labelledby="citadel-title">
        <h2 id="citadel-title" className="card-title">{t('citadel.title')}</h2>
        <p className="card-note">{t(station ? 'citadel.preview' : 'citadel.preview.anon')}</p>
        <button type="button" className="link-btn" onClick={onBack}>{t('citadel.back')}</button>
      </section>
    )
  }

  const n = Number(amount)
  const valid = Number.isInteger(n) && n >= 1 && n <= c.can_give && (station === null || n <= station.metal)
  const pct = Math.round((c.metal / Math.max(1, c.capacity)) * 100)
  const submit = (e: FormEvent) => {
    e.preventDefault()
    if (!valid) return
    if (!pending || pending.n !== n) {
      setPending({ n, id: newDonationId() }) // premier clic : on redit la quantité, rien n'est envoyé
      return
    }
    const p = pending
    setGift(null)
    // Échec (réseau, serveur) : la confirmation reste armée avec le MÊME identifiant ; renvoyer ne peut pas donner deux fois
    void act(() => api.guildDonate(p.n, p.id)).then((ok) => {
      if (!ok) return
      setPending(null)
      setAmount('')
      setGift(p.n)
    })
  }

  return (
    <section className="side card" aria-labelledby="citadel-title">
      <h2 id="citadel-title" className="card-title">
        {g.emblem && <Emblem symbol={g.emblem.symbol} color={g.emblem.color} size={22} />} {t('citadel.title')} : {g.name}
      </h2>
      <dl className="stats">
        <dt>{t('citadel.stock')}</dt>
        <dd>
          <div className="meter" role="meter" aria-label={t('citadel.stock')} aria-valuemin={0} aria-valuemax={c.capacity} aria-valuenow={c.metal}>
            <div className="meter-fill" style={{ width: `${pct}%` }} />
          </div>
          <span>{tf('citadel.stock.value', { n: c.metal, cap: c.capacity })}</span>
        </dd>
      </dl>
      {station && <p className="card-note">{tf('citadel.mine', { n: station.metal })}</p>}

      {g.frozen || g.dissolving ? (
        <p className="card-error" role="status">{t(g.dissolving ? 'guild.dissolving' : 'guild.frozen')}</p>
      ) : (
      <form onSubmit={submit} aria-label={t('citadel.donate.title')}>
        <h3 className="card-sub">{t('citadel.donate.title')}</h3>
        <p className="card-note">{tf('citadel.donate.rules', { cap: c.daily_cap })}</p>
        <p className="card-note">{c.can_give > 0 ? tf('citadel.donate.left', { n: c.can_give }) : tf('citadel.donate.none', { cap: c.daily_cap })}</p>
        {c.can_give > 0 && (
          <>
            <label className="field">
              <span>{t('citadel.donate.amount')}</span>
              <input
                inputMode="numeric"
                value={amount}
                maxLength={6}
                onChange={(e) => {
                  setAmount(e.target.value.replace(/[^0-9]/g, ''))
                  setPending(null)
                }}
              />
            </label>
            <button type="submit" className="primary-btn" disabled={busy || !valid}>
              {pending && pending.n === n ? tf('citadel.donate.confirm', { n }) : valid ? tf('citadel.donate.submit', { n }) : t('citadel.donate.submit.empty')}
            </button>
          </>
        )}
      </form>
      )}
      {notice && (
        <p className={notice === 'guild.done' ? 'card-ok' : 'card-error'} role={notice === 'guild.done' ? 'status' : 'alert'}>
          {notice === 'guild.done' && gift !== null ? tf('citadel.donate.done', { n: gift }) : t(notice)}
        </p>
      )}

      {view?.event && !g.frozen && !g.dissolving && (
        <GuildEventBlock event={view.event} stock={c.metal} canInstall={g.can.includes('install')} busy={busy} act={actOther} />
      )}

      {c.contributions.length > 0 && (
        <>
          <h3 className="card-sub">{t('citadel.contributions')}</h3>
          <ul className="guild-list" aria-label={t('citadel.contributions')}>
            {c.contributions.map((m) => <li key={m.username}>{tf('citadel.contribution', { name: m.username, n: m.total })}</li>)}
          </ul>
        </>
      )}
      {c.recent.length > 0 && (
        <details>
          <summary>{t('citadel.recent')}</summary>
          <ul className="guild-list" aria-label={t('citadel.recent')}>
            {c.recent.map((r, i) => <li key={`${r.at}-${i}`}>{tf('citadel.recent.line', { name: r.username ?? t('guild.someone'), n: r.amount })}</li>)}
          </ul>
        </details>
      )}
      <button type="button" className="link-btn" onClick={onBack}>{t('citadel.back')}</button>
    </section>
  )
}
