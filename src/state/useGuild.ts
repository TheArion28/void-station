import { useCallback, useEffect, useRef, useState } from 'react'
import { api, type ApiResult, type GuildSearch, type GuildView, type StationState } from '../api/client'
import { errorId } from '../i18n/errors'
import type { StringId } from '../i18n/t'

/** Codes d'erreur des guildes -> texte. Les autres codes (réseau, session, métal…) gardent le texte commun. */
const GUILD_ERRORS: Record<string, StringId> = {
  invalid_value: 'guild.err.invalid',
  guild_name_invalid: 'guild.err.name_invalid',
  guild_name_taken: 'guild.err.name_taken',
  already_in_guild: 'guild.err.already_in_guild',
  not_in_guild: 'guild.err.not_in_guild',
  guild_full: 'guild.err.full',
  unknown_player: 'guild.err.unknown_player',
  player_in_guild: 'guild.err.player_in_guild',
  already_invited: 'guild.err.already_invited',
  already_requested: 'guild.err.already_requested',
  too_many_requests: 'guild.err.too_many_requests',
  too_many_invites: 'guild.err.too_many_invites',
  request_expired: 'guild.err.expired',
  request_not_found: 'guild.err.not_found',
  guild_not_found: 'guild.err.guild_not_found',
  guild_frozen: 'guild.err.frozen',
  guild_dissolving: 'guild.err.dissolving',
  emblem_locked: 'guild.err.emblem_locked',
  founder_must_transfer: 'guild.err.founder_must_transfer',
  join_closed: 'guild.err.join_closed',
  forbidden_role: 'guild.err.forbidden',
  cannot_target_self: 'guild.err.self',
  target_not_officer: 'guild.err.not_officer',
  not_a_member: 'guild.err.not_member',
  donation_cap: 'guild.err.donation_cap',
  guild_storage_full: 'guild.err.storage_full',
  idempotency_conflict: 'guild.err.conflict',
  no_guild_event: 'guild.err.no_event',
  guild_event_expired: 'guild.err.event_expired',
  already_analyzed: 'guild.err.already_analyzed',
  analyses_missing: 'guild.err.analyses_missing',
  guild_metal_missing: 'guild.err.metal_missing',
}

export const guildErrorId = (code: string): StringId => GUILD_ERRORS[code] ?? errorId(code)

/**
 * Guilde du joueur (0.2-1). Lue à l'arrivée sur la station, relue après chaque action (la réponse EST la vue à jour) et
 * quand une notification de guilde arrive (le compteur de non-lus change). Jamais bloquante : une erreur de lecture laisse
 * simplement le bloc vide ; une erreur d'action affiche un message et relit l'état réel plutôt que de deviner.
 */
export function useGuild(ready: boolean, unread: number | undefined, applyStation: (s: StationState) => void, onStale: () => void) {
  const [view, setView] = useState<GuildView | null>(null)
  const [search, setSearch] = useState<GuildSearch | null>(null)
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState<StringId | null>(null)
  // 0.2-5 : résultat du partage après le départ du dernier membre (affiché une fois, jusqu'à l'action suivante)
  const [dissolution, setDissolution] = useState<{ paid: number; lost: number } | null>(null)
  const alive = useRef(true)

  useEffect(() => {
    alive.current = true
    return () => {
      alive.current = false
    }
  }, [])

  useEffect(() => {
    if (!ready) return
    let current = true
    void api.guild().then((r) => {
      if (current && alive.current && r.ok) setView(r.data)
    })
    return () => {
      current = false
    }
  }, [ready, unread])

  // Déconnexion : rien du joueur précédent ne reste affiché (nettoyage à la sortie de l'état « prêt » seulement, pas à chaque relecture)
  useEffect(() => {
    if (!ready) return
    return () => {
      setView(null)
      setSearch(null)
      setNotice(null)
      setDissolution(null)
    }
  }, [ready])

  const act = useCallback(
    async (call: () => Promise<ApiResult<GuildView>>) => {
      setBusy(true)
      setNotice(null)
      setDissolution(null)
      const r = await call()
      if (!alive.current) return false
      let done = false
      if (r.ok) {
        const { station, dissolution: d, ...rest } = r.data
        delete (rest as { donation?: unknown }).donation
        setView(rest)
        if (d) setDissolution(d)
        if (station) applyStation(station)
        setNotice('guild.done')
        done = true
      } else if (r.error === 'auth') {
        onStale()
      } else {
        setNotice(guildErrorId(r.error))
        const g = await api.guild()
        if (alive.current && g.ok) setView(g.data)
        // Un refus de création (métal, relais) peut venir d'un état de station dépassé : on le relit aussi
        onStale()
      }
      setBusy(false)
      return done
    },
    [applyStation, onStale],
  )

  const find = useCallback(async (q: string) => {
    setNotice(null)
    const r = await api.guildSearch(q)
    if (!alive.current) return
    if (r.ok) setSearch(r.data)
    else setNotice(guildErrorId(r.error))
  }, [])

  return { view, search, busy, notice, dissolution, act, find }
}
