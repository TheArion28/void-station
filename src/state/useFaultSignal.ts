import { useEffect, useRef } from 'react'
import type { StationState } from '../api/client'
import { alarm } from '../audio/ambience'
import { t } from '../i18n/t'

type Seen = { fault: boolean; shed: boolean }

/**
 * Signal de panne (DEC-085), front uniquement :
 * - titre de l'onglet « ⚠ Panne – VOID STATION » tant que la panne dure, pour la voir depuis un autre onglet ;
 * - deux notes au DÉBUT de la panne, puis au début du délestage de l'extracteur (si le son est activé).
 * Aucune note au chargement de la page : seul un changement d'état observé pendant la partie déclenche le son.
 */
export function useFaultSignal(state: StationState | null): void {
  const seen = useRef<Seen | null>(null)

  useEffect(() => {
    if (state === null) {
      seen.current = null
      document.title = t('app.title')
      return
    }
    const fault = state.energy.fault.ongoing
    const shed = fault && state.extractor.shed
    const before = seen.current
    if (before !== null) {
      if (fault && !before.fault) alarm('fault')
      else if (shed && !before.shed) alarm('shed')
    }
    seen.current = { fault, shed }
    document.title = fault ? t('fault.title') : t('app.title')
  }, [state])

  useEffect(() => () => {
    document.title = t('app.title')
  }, [])
}
