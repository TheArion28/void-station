import { useCallback, useEffect, useRef, useState } from 'react'
import { api, type InboxData, type ReportResponse } from '../api/client'

// 90 s : distinct des rythmes de relecture de la station (5, 15, 60 s), qui ne doivent pas être confondus
const INBOX_POLL_MS = 90000

/**
 * Journal du joueur (0.1b-8B) : rapport de retour et notifications internes.
 * Jamais bloquant : une erreur de ces routes laisse simplement le bloc vide, la station reste jouable.
 * Le client ne renvoie au serveur que la borne du rapport qu'il a reçue, des identifiants de notification, la borne max_id
 * de la liste qu'il affiche (« tout marquer comme lu » ne marque jamais ce qu'il n'a pas reçu) ou un réglage.
 *
 * signal : un état du jeu dont le changement crée des notifications (ici : un événement s'ouvre ou se ferme). Quand il change, la
 * boîte est relue aussitôt au lieu d'attendre le prochain passage à 90 s. Aucun minuteur de plus. undefined = état pas encore
 * connu : ni l'arrivée sur la station ni la déconnexion ne comptent comme un changement.
 */
export function useJournal(ready: boolean, signal?: boolean) {
  const [report, setReport] = useState<ReportResponse | null>(null)
  const [inbox, setInbox] = useState<InboxData | null>(null)
  const alive = useRef(true)

  useEffect(() => {
    alive.current = true
    return () => {
      alive.current = false
    }
  }, [])

  const loadInbox = useCallback(async () => {
    const r = await api.inbox()
    if (alive.current && r.ok) setInbox(r.data)
  }, [])

  // À chaque arrivée sur la station (connexion, rechargement) : un rapport, et la liste des notifications
  useEffect(() => {
    if (!ready) return
    let current = true
    void api.report().then((r) => {
      if (current && alive.current && r.ok) setReport(r.data)
    })
    void loadInbox()
    const id = window.setInterval(() => {
      if (!document.hidden) void loadInbox()
    }, INBOX_POLL_MS)
    return () => {
      // Déconnexion : rien du joueur précédent ne reste affiché
      current = false
      window.clearInterval(id)
      setReport(null)
      setInbox(null)
    }
  }, [ready, loadInbox])

  const ackReport = useCallback(async () => {
    const until = report?.until
    setReport(null)
    if (until !== undefined) await api.reportAck(until)
  }, [report])

  const lastSignal = useRef(signal)
  useEffect(() => {
    const before = lastSignal.current
    lastSignal.current = signal
    if (ready && before !== undefined && signal !== undefined && before !== signal) void loadInbox()
  }, [signal, ready, loadInbox])

  const apply = useCallback((r: Awaited<ReturnType<typeof api.inbox>>) => {
    if (alive.current && r.ok) setInbox(r.data)
  }, [])

  const markRead = useCallback(async (ids: number[]) => apply(await api.inboxRead(ids)), [apply])
  // La borne est celle de la liste que le joueur a sous les yeux : un message arrivé depuis reste non lu
  const upto = inbox?.max_id ?? 0
  const markAllRead = useCallback(async () => {
    if (upto < 1) return
    apply(await api.inboxReadAll(upto))
  }, [apply, upto])
  const setMute = useCallback(async (mute: boolean) => apply(await api.inboxMute(mute)), [apply])

  return { report: report?.report ?? null, inbox, ackReport, markRead, markAllRead, setMute }
}
