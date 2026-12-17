import { useCallback, useEffect, useRef, useState } from 'react'
import { api, type EventView, type StationState } from '../api/client'
import { errorId } from '../i18n/errors'
import type { StringId } from '../i18n/t'

/**
 * Événement d'instabilité (0.1b-8C). Le serveur décide de tout : coût, durée, cible cachée, indices, résultat, effet.
 * Le client n'envoie que la valeur essayée (entier de 1 à 7).
 *
 * Aucun nouveau minuteur : l'événement est relu quand le RÉSUMÉ de la station (déjà relu à 5, 15 ou 60 s) change
 * (ouverture, fermeture, effet en attente), et après chaque essai. Jamais bloquant : une erreur laisse simplement le bloc vide.
 */
export function useEvent(
  ready: boolean,
  summary: StationState['event'] | undefined,
  applyStation: (s: StationState) => void,
  onStale: () => void,
) {
  const [view, setView] = useState<EventView | null>(null)
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState<StringId | null>(null)
  const alive = useRef(true)

  useEffect(() => {
    alive.current = true
    return () => {
      alive.current = false
    }
  }, [])

  const open = summary?.open ?? false
  const pending = summary?.effect_pending ?? false

  // Arrivée sur la station, puis à chaque changement du résumé (ouverture, fermeture, effet appliqué)
  useEffect(() => {
    if (!ready) return
    let current = true
    void api.event().then((r) => {
      if (current && alive.current && r.ok) setView(r.data.event)
    })
    return () => {
      // Déconnexion : rien du joueur précédent ne reste affiché
      current = false
      setView(null)
      setNotice(null)
    }
  }, [ready, open, pending])

  const calibrate = useCallback(
    async (value: number) => {
      setBusy(true)
      setNotice(null)
      const r = await api.calibrate(value)
      if (!alive.current) return
      if (r.ok) {
        setView(r.data.event)
        applyStation(r.data.station)
      } else if (r.error === 'auth') {
        onStale()
      } else {
        setNotice(errorId(r.error))
        // Événement terminé entre-temps, solde insuffisant… : on relit l'état réel plutôt que de deviner
        const e = await api.event()
        if (alive.current && e.ok) setView(e.data.event)
        onStale()
      }
      setBusy(false)
    },
    [applyStation, onStale],
  )

  return { view, busy, notice, calibrate }
}
