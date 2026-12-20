import { useCallback, useEffect, useRef, useState } from 'react'
import { api, type ApiResult, type StationState } from '../api/client'
import { errorId } from '../i18n/errors'
import type { StringId } from '../i18n/t'

export type Phase = 'loading' | 'anonymous' | 'ready' | 'error'

/** État du joueur : session, station, actions. Le serveur décide de tout ; ici on affiche et on demande. */
export function useGame() {
  const [phase, setPhase] = useState<Phase>('loading')
  const [state, setState] = useState<StationState | null>(null)
  const [username, setUsername] = useState<string | null>(null)
  const [revision, setRevision] = useState(0)
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState<StringId | null>(null)
  const alive = useRef(true)

  useEffect(() => {
    alive.current = true
    return () => {
      alive.current = false
    }
  }, [])

  const apply = useCallback((s: StationState) => {
    setState(s)
    setRevision((n) => n + 1)
    setPhase('ready')
  }, [])

  const toAnonymous = useCallback(() => {
    setState(null)
    setUsername(null)
    setPhase('anonymous')
  }, [])

  // Premier chargement : GET /api/station ne crée aucune session pour un visiteur anonyme (401)
  const onBootstrap = useCallback(
    async (r: ApiResult<StationState>) => {
      if (!alive.current) return
      if (r.ok) {
        const s = await api.session()
        if (!alive.current) return
        if (s.ok) setUsername(s.data.username)
        apply(r.data)
      } else if (r.error === 'auth') {
        toAnonymous()
      } else {
        setPhase('error')
      }
    },
    [apply, toAnonymous],
  )

  useEffect(() => {
    void api.station().then(onBootstrap)
  }, [onBootstrap])

  const refresh = useCallback(async () => {
    const r = await api.station()
    if (!alive.current) return
    if (r.ok) apply(r.data)
    else if (r.error === 'auth') toAnonymous()
  }, [apply, toAnonymous])

  // Relecture régulière : 5 s pendant une réparation, 15 s quand l'extracteur tourne ou pendant une panne,
  // 60 s sinon (une panne décidée par le personnel doit finir par apparaître sans recharger la page)
  const relayState = state?.relay.state
  const extractorOn = state?.extractor.active
  const faultOn = state?.energy.fault.ongoing
  useEffect(() => {
    if (phase !== 'ready') return
    const delay = relayState === 'repairing' ? 5000 : extractorOn || faultOn ? 15000 : 60000
    const id = window.setInterval(() => {
      if (!document.hidden) void refresh()
    }, delay)
    return () => window.clearInterval(id)
  }, [phase, relayState, extractorOn, faultOn, refresh])

  useEffect(() => {
    if (phase !== 'ready') return
    const onVisible = () => {
      if (!document.hidden) void refresh()
    }
    document.addEventListener('visibilitychange', onVisible)
    return () => document.removeEventListener('visibilitychange', onVisible)
  }, [phase, refresh])

  const act = useCallback(
    async (kind: 'repair' | 'extract' | 'storage') => {
      setBusy(true)
      setNotice(null)
      const r = kind === 'repair' ? await api.repair() : kind === 'extract' ? await api.extract() : await api.storage()
      if (!alive.current) return
      if (r.ok) {
        apply(r.data)
      } else if (r.error === 'auth') {
        toAnonymous()
      } else {
        setNotice(errorId(r.error))
        void refresh()
      }
      setBusy(false)
    },
    [apply, toAnonymous, refresh],
  )

  const loggedIn = useCallback(async () => {
    const s = await api.session()
    if (!alive.current) return
    if (s.ok) setUsername(s.data.username)
    const r = await api.station()
    if (!alive.current) return
    if (r.ok) apply(r.data)
    else setPhase('error')
  }, [apply])

  const logout = useCallback(async () => {
    await api.logout()
    if (!alive.current) return
    setNotice(null)
    toAnonymous()
  }, [toAnonymous])

  const reload = useCallback(() => {
    setPhase('loading')
    void api.station().then(onBootstrap)
  }, [onBootstrap])

  return { phase, state, username, revision, busy, notice, act, refresh, loggedIn, logout, reload, applyState: apply }
}
