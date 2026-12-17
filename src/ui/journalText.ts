import type { InboxItem, ReturnReportData } from '../api/client'
import { t, tf } from '../i18n/t'

// Textes du journal du joueur (0.1b-8B). Le serveur ne fournit que des types et des entiers : le texte vient d'ici.

/** Durée lisible : « 45 min », « 2 h 05 », « 3 j 4 h ». */
export function awayText(seconds: number): string {
  const m = Math.floor(Math.max(0, seconds) / 60)
  const d = Math.floor(m / 1440)
  const h = Math.floor((m % 1440) / 60)
  if (d > 0) return `${d} j ${h} h`
  if (h > 0) return `${h} h ${String(m % 60).padStart(2, '0')}`
  return `${m} min`
}

/** Lignes du rapport : uniquement ce que le serveur a constaté (il n'invente rien, ici non plus). */
export function reportLines(r: ReturnReportData): string[] {
  const lines = [tf('report.away', { d: awayText(r.away_seconds) })]
  if (r.metal > 0) lines.push(tf('report.metal', { n: r.metal }))
  if (r.relay_repaired > 0) lines.push(t('report.relay'))
  if (r.faults > 0) lines.push(tf('report.faults', { n: r.faults }))
  if (r.faults_ended > 0) lines.push(tf('report.faults_ended', { n: r.faults_ended }))
  if (r.shed_minutes > 0) lines.push(tf('report.shed', { n: r.shed_minutes }))
  if (r.storage_full > 0) lines.push(t('report.storage'))
  lines.push(tf('report.battery', { n: r.battery_percent }))
  return lines
}

/** Texte d'une notification, choisi selon son type. Un type inconnu donne un texte générique (jamais de texte du serveur). */
export function itemText(item: InboxItem): string {
  const [p1] = item.params
  switch (item.kind) {
    case 'fault_started': return tf('inbox.fault_started', { min: p1 })
    case 'shed': return t('inbox.shed')
    case 'fault_ended': return p1 > 0 ? tf('inbox.fault_ended.shed', { min: p1 }) : t('inbox.fault_ended')
    case 'storage_full': return tf('inbox.storage_full', { cap: p1 })
    case 'relay_repaired': return t('inbox.relay_repaired')
    default: return t('inbox.unknown')
  }
}
