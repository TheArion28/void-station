import type { ReturnReportData } from '../api/client'
import { t } from '../i18n/t'
import { reportLines } from './journalText'

/** Rapport de retour (cahier 9.2) : affiché dans le panneau de station, donc dans la grille sur petit écran. */
export default function ReturnReport({ report, onAck }: { report: ReturnReportData; onAck: () => void }) {
  return (
    <section className="card-report" aria-labelledby="report-title">
      <h3 id="report-title" className="card-sub">{t('report.title')}</h3>
      <ul>
        {reportLines(report).map((line) => <li key={line}>{line}</li>)}
      </ul>
      <button type="button" className="primary-btn" onClick={onAck}>{t('report.ack')}</button>
    </section>
  )
}
