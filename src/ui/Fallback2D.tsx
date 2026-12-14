import { t } from '../i18n/t'
import type { HotspotInfo } from '../stations/Hotspot'

type Props = { selected: string | null; infos: Record<string, HotspotInfo> }

export default function Fallback2D({ selected, infos }: Props) {
  const info = selected ? infos[selected] : null

  return (
    <main className="fallback">
      <p className="fallback-note" role="status">{t('fallback.notice')}</p>
      {info ? (
        <section className="holo-panel fallback-panel" aria-label={info.title}>
          <div className="holo-title">{info.title}</div>
          <div className="holo-status">{info.status}</div>
          <ul>
            {info.lines.map((line) => (
              <li key={line}>{line}</li>
            ))}
          </ul>
        </section>
      ) : (
        <p className="fallback-hint">{t('fallback.hint')}</p>
      )}
    </main>
  )
}
