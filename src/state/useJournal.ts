import { useCallback, useEffect, useRef, useState } from 'react'
import { api, type InboxData, type ReportResponse } from '../api/client'

// 90 s : distinct des rythmes de relecture de la station (5, 15, 60 s), qui ne doivent pas être confondus
const INBOX_POLL_MS = 90000

/**
 * Journal du joueur (0.1b-8B) : rapport de retour et notifications internes.
 * Jamais bloquant : une erreur de ces routes laisse simplement le bloc vide, la station reste jouable.
 * Le client ne renvoie au serveur que la borne du rapport qu'il a reçue, des identifiants de notification ou un réglage.
 */
export function useJournal(ready: boolean) {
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

  const apply = useCallback((r: Awaited<ReturnType<typeof api.inbox>>) => {
    if (alive.current && r.ok) setInbox(r.data)
  }, [])

  const markRead = useCallback(async (ids: number[]) => apply(await api.inboxRead(ids)), [apply])
  const markAllRead = useCallback(async () => apply(await api.inboxReadAll()), [apply])
  const setMute = useCallback(async (mute: boolean) => apply(await api.inboxMute(mute)), [apply])

  return { report: report?.report ?? null, inbox, ackReport, markRead, markAllRead, setMute }
}
