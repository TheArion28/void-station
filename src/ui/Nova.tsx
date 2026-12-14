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

// Mode réel : pas de batterie ni d'éclairage en 0.1a, les messages décrivent ce qui existe
const FOCUS_GAME: Record<string, StringId> = {
  reactor: 'nova.game.reactor',
  extractor: 'nova.game.extractor',
  command: 'nova.focus.command',
}

function gameMessage(game: StationState): StringId {
  if (game.relay.state === 'broken') return 'nova.game.relay.broken'
  if (game.relay.state === 'repairing') return 'nova.game.relay.repairing'
  if (!game.extractor.active) return 'nova.game.relay.ready'
  return game.extractor.full ? 'nova.game.extractor.full' : 'nova.game.extractor.running'
}

type Props = { station: StationId; selected: string | null; game: StationState | null }

export default function Nova({ station, selected, game }: Props) {
  const idle: StringId = station === 'citadel' ? 'nova.idle.citadel' : 'nova.idle.outpost'
  const base: StringId = game ? gameMessage(game) : idle
  const focus = game ? FOCUS_GAME : FOCUS
  const messageId: StringId = selected ? (focus[selected] ?? base) : base

  return (
    <aside className="nova" aria-live="polite">
      <div className="nova-head">
        <span className="nova-dot" aria-hidden="true" />
        <strong>{t('nova.name')}</strong>
        <span className="nova-stage">{t('nova.stage')}</span>
      </div>
      <p key={messageId} className="nova-text">{t(messageId)}</p>
    </aside>
  )
}
