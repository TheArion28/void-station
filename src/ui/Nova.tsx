import { t, type StringId } from '../i18n/t'
import type { StationId } from '../stations/types'

const FOCUS: Record<string, StringId> = {
  reactor: 'nova.focus.reactor',
  extractor: 'nova.focus.extractor',
  command: 'nova.focus.command',
  core: 'nova.focus.core',
  dock: 'nova.focus.dock',
  council: 'nova.focus.council',
}

export default function Nova({ station, selected }: { station: StationId; selected: string | null }) {
  const idle: StringId = station === 'citadel' ? 'nova.idle.citadel' : 'nova.idle.outpost'
  const messageId: StringId = selected ? FOCUS[selected] ?? idle : idle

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