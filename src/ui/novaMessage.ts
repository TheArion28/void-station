import type { StationState } from '../api/client'
import type { StringId } from '../i18n/t'

/** Message de N.O.V.A. selon l'état réel de la station. Fichier à part : un fichier de composant ne doit exporter que des composants (rechargement à chaud). */
export function gameMessage(game: StationState): StringId {
  if (game.relay.state === 'broken') return 'nova.game.relay.broken'
  if (game.relay.state === 'repairing') return 'nova.game.relay.repairing'
  if (game.energy.fault.ongoing) {
    if (!game.extractor.active) return 'nova.game.fault.idle'
    if (game.extractor.shed) return 'nova.game.fault.shed'
    return game.energy.lighting ? 'nova.game.fault.battery' : 'nova.game.fault.lighting'
  }
  if (!game.extractor.active) return 'nova.game.relay.ready'
  return game.extractor.full ? 'nova.game.extractor.full' : 'nova.game.extractor.running'
}
