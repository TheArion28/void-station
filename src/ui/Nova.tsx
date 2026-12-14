import { t, type StringId } from '../i18n/t'

const FOCUS: Record<string, StringId> = {
  reactor: 'nova.focus.reactor',
  extractor: 'nova.focus.extractor',
  command: 'nova.focus.command',
}

export default function Nova({ selected }: { selected: string | null }) {
  const messageId: StringId = selected ? FOCUS[selected] ?? 'nova.idle' : 'nova.idle'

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