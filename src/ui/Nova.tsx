import type { StationState } from '../api/client'
import { t } from '../i18n/t'
import type { StringId } from '../i18n/t'
import type { StationId } from '../stations/types'

const FOCUS: Record<string, StringId> = {
  reactor: 'nova.focus.reactor',
  extractor: 'nova.focus.extractor',
  command: 'nova.focus.command',
  core: 'nova.focus.core',
  dock: 'nova.focus.dock',
  council: 'nova.focus.council',
}

/** Mode réel : les messages décrivent l'état réel de la station (relais, panne, délestage). */
function gameFocus(id: string, game: StationState): StringId | undefined {
  if (id === 'reactor') return game.energy.fault.ongoing ? 'nova.game.reactor.fault' : 'nova.game.reactor'
  if (id === 'extractor') return game.extractor.shed ? 'nova.game.extractor.shed' : 'nova.game.extractor'
  if (id === 'command') return 'nova.focus.command'
  return undefined
}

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

type Props = { station: StationId; selected: string | null; game: StationState | null }

export default function Nova({ station, selected, game }: Props) {
  const idle: StringId = station === 'citadel' ? 'nova.idle.citadel' : 'nova.idle.outpost'
  const base: StringId = game ? gameMessage(game) : idle
  const focused: StringId | undefined = selected ? (game ? gameFocus(selected, game) : FOCUS[selected]) : undefined
  const messageId: StringId = focused ?? base
  const fault = game?.energy.fault.ongoing === true

  return (
    <aside className={fault ? 'nova fault' : 'nova'} aria-live="polite">
      {fault && <div className="nova-alert">{t('fault.banner')}</div>}
      <div className="nova-head">
        <span className="nova-dot" aria-hidden="true" />
        <strong>{t('nova.name')}</strong>
        <span className="nova-stage">{t('nova.stage')}</span>
      </div>
      <p key={messageId} className="nova-text">{t(messageId)}</p>
    </aside>
  )
}
