import { useState } from 'react'
import type { InboxData, InboxItem } from '../api/client'
import { t, tf, type StringId } from '../i18n/t'
import { itemText } from './journalText'

const PRIORITY: Record<InboxItem['priority'], StringId> = {
  critical: 'inbox.priority.critical',
  important: 'inbox.priority.important',
  info: 'inbox.priority.info',
}

function when(at: number): string {
  return new Date(at * 1000).toLocaleString('fr-FR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })
}

type Props = {
  data: InboxData
  onRead: (ids: number[]) => void
  onReadAll: () => void
  onMute: (mute: boolean) => void
}

/** Centre de notifications (cahier 9.3), dans le panneau de station : jamais un bloc flottant sur la scène. */
export default function Inbox({ data, onRead, onReadAll, onMute }: Props) {
  const [open, setOpen] = useState(false)
  return (
    <section className="inbox" aria-labelledby="inbox-title">
      <h3 id="inbox-title" className="card-sub">{t('inbox.title')}</h3>
      <button type="button" className="link-btn" aria-expanded={open} aria-controls="inbox-list" onClick={() => setOpen((o) => !o)}>
        {data.unread > 0 ? tf('inbox.toggle.unread', { n: data.unread }) : t('inbox.toggle')}
      </button>
      {open && (
        <div id="inbox-list">
          {data.items.length === 0 && <p className="card-note">{t('inbox.empty')}</p>}
          <ul className="inbox-list">
            {data.items.map((item) => (
              <li key={item.id} className={`inbox-item ${item.priority}${item.read ? ' read' : ''}`}>
                <span className="inbox-meta">{t(PRIORITY[item.priority])} · {when(item.at)}{item.read ? '' : ` · ${t('inbox.new')}`}</span>
                <span className="inbox-text">{itemText(item)}</span>
                {!item.read && (
                  <button type="button" className="link-btn" onClick={() => onRead([item.id])}>{t('inbox.mark')}</button>
                )}
              </li>
            ))}
          </ul>
          <div className="inbox-tools">
            <button type="button" className="link-btn" disabled={data.unread === 0} onClick={onReadAll}>{t('inbox.mark_all')}</button>
            <label className="inbox-mute">
              <input type="checkbox" checked={data.mute_info} onChange={(e) => onMute(e.target.checked)} /> {t('inbox.mute')}
            </label>
          </div>
        </div>
      )}
    </section>
  )
}
