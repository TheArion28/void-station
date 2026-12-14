import { t } from '../i18n/t'
import { HOTSPOT_INFOS } from '../stations/infos'

export default function Fallback2D({ selected }: { selected: string | null }) {
  const info = selected ? HOTSPOT_INFOS[selected] : null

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