import { useState, type FormEvent } from 'react'
import type { ApiResult, GuildInfo, GuildLogEntry, GuildMember, GuildMode, GuildSearch, GuildView, StationState } from '../api/client'
import { api } from '../api/client'
import { t, tf, type StringId } from '../i18n/t'
import Emblem from './Emblem'
import { EMBLEM_COLORS, EMBLEM_SYMBOLS, colorName, symbolName } from './emblemCatalog'

type Act = (call: () => Promise<ApiResult<GuildView>>) => Promise<boolean>

type Props = {
  view: GuildView
  station: StationState
  search: GuildSearch | null
  busy: boolean
  notice: StringId | null
  // 0.2-5 : partage reçu au départ du dernier membre (null sinon)
  dissolution?: { paid: number; lost: number } | null
  act: Act
  onSearch: (q: string) => void
  username: string | null
}

const MODES: GuildMode[] = ['open', 'invite', 'request']
const MODE_TEXT: Record<GuildMode, StringId> = { open: 'guild.mode.open', invite: 'guild.mode.invite', request: 'guild.mode.request' }
const ROLE_TEXT: Record<GuildMember['role'], StringId> = { founder: 'guild.role.founder', officer: 'guild.role.officer', member: 'guild.role.member' }

function logText(e: GuildLogEntry): string {
  const vars = { actor: e.actor ?? t('guild.someone'), target: e.target ?? t('guild.someone') }
  const id = `guild.log.${e.action}`
  const known = ['created', 'joined', 'accepted', 'left', 'kicked', 'invited', 'requested', 'declined', 'cancelled', 'role_changed', 'founder_transferred', 'mode_changed', 'dissolved', 'renamed', 'frozen', 'unfrozen', 'founder_succeeded', 'emblem_set', 'dissolving']
  return known.includes(e.action) ? tf(id as StringId, vars) : t('guild.log.other')
}

/**
 * Guilde (0.2-1), DANS le panneau de station (grille de layout.css : aucun chevauchement). Les boutons ne font que demander :
 * le serveur décide du coût, de la limite et des droits. Les boutons affichés suivent la liste « can » donnée par le serveur.
 * Les actions qui retirent quelqu'un ou cèdent un rôle demandent une confirmation (second clic).
 */
export default function GuildPanel({ view, station, search, busy, notice, dissolution, act, onSearch, username }: Props) {
  const g = view.guild
  const invites = view.invites.length
  return (
    <details className="guild" open={g !== null || invites > 0}>
      <summary className="card-sub">
        {t('guild.title')}
        {g ? ` : ${g.name}` : invites > 0 ? ` (${invites})` : ''}
      </summary>
      {!g && dissolution && (
        <p className="card-ok" role="status">
          {dissolution.paid > 0 ? tf('guild.dissolved.paid', { n: dissolution.paid }) : t('guild.dissolved.none')}
          {dissolution.lost > 0 && ` ${tf('guild.dissolved.lost', { n: dissolution.lost })}`}
        </p>
      )}
      {g ? <Member g={g} busy={busy} act={act} username={username} /> : <Outside view={view} station={station} search={search} busy={busy} act={act} onSearch={onSearch} />}
      {notice && <p className={notice === 'guild.done' ? 'card-ok' : 'card-error'} role={notice === 'guild.done' ? 'status' : 'alert'}>{t(notice)}</p>}
    </details>
  )
}

function Outside({ view, station, search, busy, act, onSearch }: Omit<Props, 'notice' | 'username' | 'dissolution'>) {
  const [name, setName] = useState('')
  const [mode, setMode] = useState<GuildMode>('invite')
  const [q, setQ] = useState('')
  const cost = view.settings.create_cost
  const noRelay = station.relay.state !== 'repaired'
  const poor = station.metal < cost
  const create = (e: FormEvent) => {
    e.preventDefault()
    void act(() => api.guildCreate(name.trim(), mode)).then((ok) => ok && setName(''))
  }
  const find = (e: FormEvent) => {
    e.preventDefault()
    onSearch(q.trim())
  }
  return (
    <>
      <p className="card-note">{t('guild.none')}</p>

      {view.invites.length > 0 && (
        <section aria-label={t('guild.invites.title')}>
          <h4 className="guild-h">{t('guild.invites.title')}</h4>
          <ul className="guild-list">
            {view.invites.map((i) => (
              <li key={i.id}>
                <span>{tf('guild.invite.line', { name: i.guild_name, n: i.members })}</span>
                <button type="button" className="small-btn" disabled={busy} onClick={() => void act(() => api.guildAnswer(i.id, true))}>{t('guild.accept')}</button>
                <button type="button" className="small-btn" disabled={busy} onClick={() => void act(() => api.guildAnswer(i.id, false))}>{t('guild.decline')}</button>
              </li>
            ))}
          </ul>
        </section>
      )}

      {view.requests.length > 0 && (
        <section aria-label={t('guild.requests.title')}>
          <h4 className="guild-h">{t('guild.requests.title')}</h4>
          <ul className="guild-list">
            {view.requests.map((r) => (
              <li key={r.id}>
                <span>{r.guild_name}</span>
                <button type="button" className="small-btn" disabled={busy} onClick={() => void act(() => api.guildCancel(r.id))}>{t('guild.cancel')}</button>
              </li>
            ))}
          </ul>
        </section>
      )}

      <form onSubmit={find} aria-label={t('guild.search.title')}>
        <h4 className="guild-h">{t('guild.search.title')}</h4>
        <label className="field">
          <span>{t('guild.search.label')}</span>
          <input value={q} maxLength={24} onChange={(e) => setQ(e.target.value)} />
        </label>
        <button type="submit" className="small-btn" disabled={busy}>{t('guild.search.submit')}</button>
      </form>
      {search && (
        search.guilds.length === 0 ? <p className="card-note">{t('guild.search.none')}</p> : (
          <ul className="guild-list" aria-label={t('guild.search.title')}>
            {search.guilds.map((s) => {
              const full = s.members >= search.max_members
              return (
                <li key={s.id}>
                  <span>{tf('guild.search.line', { name: s.name, n: s.members, max: search.max_members, mode: t(MODE_TEXT[s.mode]) })}</span>
                  {full && <span className="card-note"> {t('guild.full')}</span>}
                  {!full && s.mode === 'open' && (
                    <button type="button" className="small-btn" disabled={busy} onClick={() => void act(() => api.guildJoin(s.id))}>{t('guild.join')}</button>
                  )}
                  {!full && s.mode === 'request' && (
                    <button type="button" className="small-btn" disabled={busy} onClick={() => void act(() => api.guildRequest(s.id))}>{t('guild.ask')}</button>
                  )}
                </li>
              )
            })}
          </ul>
        )
      )}

      <form onSubmit={create} aria-label={t('guild.create.title')}>
        <h4 className="guild-h">{t('guild.create.title')}</h4>
        <label className="field">
          <span>{t('guild.create.name')}</span>
          <input value={name} minLength={3} maxLength={24} onChange={(e) => setName(e.target.value)} />
        </label>
        <p className="card-note">{t('guild.create.rules')}</p>
        <label className="field">
          <span>{t('guild.create.mode')}</span>
          <select value={mode} onChange={(e) => setMode(e.target.value as GuildMode)}>
            {MODES.map((m) => <option key={m} value={m}>{t(MODE_TEXT[m])}</option>)}
          </select>
        </label>
        <button type="submit" className="primary-btn" disabled={busy || noRelay || poor || name.trim().length < 3}>
          {cost > 0 ? tf('guild.create.submit', { cost }) : t('guild.create.free')}
        </button>
        {noRelay && <p className="card-note">{t('guild.create.need_relay')}</p>}
        {!noRelay && poor && <p className="card-note">{tf('guild.create.need_metal', { cost })}</p>}
      </form>
    </>
  )
}

function Member({ g, busy, act, username }: { g: GuildInfo; busy: boolean; act: Act; username: string | null }) {
  const [mode, setMode] = useState<GuildMode>(g.mode)
  const [who, setWho] = useState('')
  // Confirmation : « action:identifiant » armé par un premier clic, exécuté par le second
  const [armed, setArmed] = useState<string | null>(null)
  const can = (a: GuildInfo['can'][number]) => g.can.includes(a)
  const confirm = (key: string, call: () => Promise<ApiResult<GuildView>>) => {
    if (armed !== key) {
      setArmed(key)
      return
    }
    setArmed(null)
    void act(call)
  }
  const label = (key: string, text: string) => (armed === key ? tf('guild.confirm', { action: text }) : text)
  const alone = g.members.length === 1
  const invite = (e: FormEvent) => {
    e.preventDefault()
    void act(() => api.guildInvite(who.trim())).then((ok) => ok && setWho(''))
  }
  const kickable = (m: GuildMember) => (m.role === 'member' && can('kick_member')) || (m.role === 'officer' && can('kick_officer'))

  return (
    <>
      {g.frozen && <p className="card-error" role="status">{t('guild.frozen')}</p>}
      {g.dissolving && <p className="card-error" role="status">{t('guild.dissolving')}</p>}
      {g.emblem && (
        <p className="guild-emblem">
          <Emblem symbol={g.emblem.symbol} color={g.emblem.color} />
        </p>
      )}
      {can('set_emblem') && <EmblemPicker g={g} busy={busy} act={act} />}
      <p className="card-note">{tf('guild.members', { n: g.members.length, max: g.max_members })} · {t(MODE_TEXT[g.mode])} · {t(ROLE_TEXT[g.role])}</p>
      <ul className="guild-list" aria-label={t('guild.title')}>
        {g.members.map((m) => {
          const me = m.username === username
          return (
            <li key={m.id}>
              <span>{m.username} : {t(ROLE_TEXT[m.role])} {me && t('guild.you')}</span>
              {!me && can('set_role') && m.role === 'member' && (
                <button type="button" className="small-btn" disabled={busy} onClick={() => void act(() => api.guildRole(m.id, 'officer'))}>{t('guild.promote')}</button>
              )}
              {!me && can('set_role') && m.role === 'officer' && (
                <button type="button" className="small-btn" disabled={busy} onClick={() => void act(() => api.guildRole(m.id, 'member'))}>{t('guild.demote')}</button>
              )}
              {!me && can('transfer') && m.role === 'officer' && (
                <button type="button" className="small-btn" disabled={busy} onClick={() => confirm(`transfer:${m.id}`, () => api.guildTransfer(m.id))}>
                  {label(`transfer:${m.id}`, t('guild.transfer'))}
                </button>
              )}
              {!me && kickable(m) && (
                <button type="button" className="small-btn" disabled={busy} onClick={() => confirm(`kick:${m.id}`, () => api.guildKick(m.id))}>
                  {label(`kick:${m.id}`, t('guild.kick'))}
                </button>
              )}
            </li>
          )
        })}
      </ul>

      {can('set_mode') && (
        <div className="guild-row">
          <label className="field">
            <span>{t('guild.mode.label')}</span>
            <select value={mode} onChange={(e) => setMode(e.target.value as GuildMode)}>
              {MODES.map((m) => <option key={m} value={m}>{t(MODE_TEXT[m])}</option>)}
            </select>
          </label>
          <button type="button" className="small-btn" disabled={busy || mode === g.mode} onClick={() => void act(() => api.guildMode(mode))}>{t('guild.mode.save')}</button>
        </div>
      )}

      {can('invite') && (
        <form onSubmit={invite} aria-label={t('guild.invite.title')}>
          <label className="field">
            <span>{t('guild.invite.label')}</span>
            <input value={who} maxLength={24} onChange={(e) => setWho(e.target.value)} />
          </label>
          <button type="submit" className="small-btn" disabled={busy || who.trim() === ''}>{t('guild.invite.submit')}</button>
        </form>
      )}

      {g.pending.length > 0 && (
        <section aria-label={t('guild.pending.title')}>
          <h4 className="guild-h">{t('guild.pending.title')}</h4>
          <ul className="guild-list">
            {g.pending.map((p) => (
              <li key={p.id}>
                <span>{tf(p.kind === 'invite' ? 'guild.pending.invite' : 'guild.pending.request', { name: p.username })}</span>
                {p.kind === 'request' && can('answer') && (
                  <>
                    <button type="button" className="small-btn" disabled={busy} onClick={() => void act(() => api.guildAnswer(p.id, true))}>{t('guild.accept')}</button>
                    <button type="button" className="small-btn" disabled={busy} onClick={() => void act(() => api.guildAnswer(p.id, false))}>{t('guild.decline')}</button>
                  </>
                )}
                {p.kind === 'invite' && can('cancel') && (
                  <button type="button" className="small-btn" disabled={busy} onClick={() => void act(() => api.guildCancel(p.id))}>{t('guild.cancel')}</button>
                )}
              </li>
            ))}
          </ul>
        </section>
      )}

      {g.log.length > 0 && (
        <details>
          <summary>{t('guild.log.title')}</summary>
          <ul className="guild-list" aria-label={t('guild.log.title')}>
            {g.log.map((e, i) => <li key={`${e.at}-${i}`}>{logText(e)}</li>)}
          </ul>
        </details>
      )}

      {g.dissolving ? null : g.role === 'founder' && !alone ? (
        <p className="card-note">{t('guild.leave.founder')}</p>
      ) : (
        <>
        {g.role === 'founder' && <p className="card-note">{t(g.frozen ? 'guild.dissolve.frozen' : 'guild.dissolve.share')}</p>}
        <button type="button" className="link-btn" disabled={busy} onClick={() => confirm('leave', () => api.guildLeave())}>
          {label('leave', t(g.role === 'founder' ? 'guild.dissolve' : 'guild.leave'))}
        </button>
        </>
      )}
    </>
  )
}

/** 0.2-5 : choix de l'emblème collectif (fondateur, après la restauration du réacteur). Deux numéros du catalogue, rien d'autre. */
function EmblemPicker({ g, busy, act }: { g: GuildInfo; busy: boolean; act: Act }) {
  const [symbol, setSymbol] = useState(g.emblem?.symbol ?? 1)
  const [color, setColor] = useState(g.emblem?.color ?? 1)
  const same = g.emblem !== null && g.emblem.symbol === symbol && g.emblem.color === color
  const range = (n: number) => Array.from({ length: n }, (_, i) => i + 1)
  return (
    <details className="guild-emblem-pick">
      <summary>{t(g.emblem ? 'emblem.change' : 'emblem.choose')}</summary>
      <div className="guild-row">
        <label className="field">
          <span>{t('emblem.symbol')}</span>
          <select value={symbol} onChange={(e) => setSymbol(Number(e.target.value))}>
            {range(EMBLEM_SYMBOLS).map((n) => <option key={n} value={n}>{symbolName(n)}</option>)}
          </select>
        </label>
        <label className="field">
          <span>{t('emblem.color')}</span>
          <select value={color} onChange={(e) => setColor(Number(e.target.value))}>
            {range(EMBLEM_COLORS).map((n) => <option key={n} value={n}>{colorName(n)}</option>)}
          </select>
        </label>
        <Emblem symbol={symbol} color={color} decorative />
        <button type="button" className="small-btn" disabled={busy || same} onClick={() => void act(() => api.guildEmblem(symbol, color))}>{t('emblem.save')}</button>
      </div>
    </details>
  )
}
