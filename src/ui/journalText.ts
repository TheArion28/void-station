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
  // 0.1b-8C : les résultats des instabilités seulement (les essais de calibration ne sont jamais comptés)
  if ((r.events_opened ?? 0) > 0) lines.push(tf('report.events_opened', { n: r.events_opened ?? 0 }))
  if ((r.events_succeeded ?? 0) > 0) lines.push(tf('report.events_succeeded', { n: r.events_succeeded ?? 0 }))
  if ((r.events_failed ?? 0) > 0) lines.push(tf('report.events_failed', { n: r.events_failed ?? 0 }))
  // 0.2-7 : travaux du stock finis pendant l'absence
  if ((r.storage_upgraded ?? 0) > 0) lines.push(t('report.storage_upgraded'))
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
    // 0.2-7 : p1 = niveau atteint, p2 = nouvelle capacité
    case 'storage_upgraded': return tf('inbox.storage_upgraded', { n: p1, cap: item.params[1] ?? 0 })
    case 'relay_repaired': return t('inbox.relay_repaired')
    case 'event_opened': return tf('inbox.event_opened', { h: p1 })
    case 'event_succeeded': return p1 === 1 ? t('inbox.event_succeeded.one') : tf('inbox.event_succeeded', { n: p1 })
    case 'event_failed': return p1 === 2 ? t('inbox.event_failed.timeout') : t('inbox.event_failed.attempts')
    // 0.2-1 : guildes (p1 = numéro de la guilde, jamais affiché)
    case 'guild_invite': return t('inbox.guild_invite')
    case 'guild_request': return t('inbox.guild_request')
    case 'guild_accepted': return t('inbox.guild_accepted')
    case 'guild_kicked': return t('inbox.guild_kicked')
    // 0.2-3 : événement de guilde (p1 = guilde, p2 = événement : jamais affichés)
    case 'guild_event_opened': return t('inbox.guild_event_opened')
    case 'guild_event_succeeded': return t('inbox.guild_event_succeeded')
    case 'guild_event_failed': return t('inbox.guild_event_failed')
    // 0.2-5 : succession (p1 = guilde) ; dissolution (p1 = guilde, p2 = métal versé, p3 = métal perdu faute de place)
    case 'guild_founder_succeeded': return t('inbox.guild_founder_succeeded')
    case 'guild_founder_replaced': return t('inbox.guild_founder_replaced')
    case 'guild_dissolved': {
      const [, paid = 0, lost = 0] = item.params
      const base = paid > 0 ? tf('inbox.guild_dissolved.paid', { n: paid }) : t('inbox.guild_dissolved')
      return lost > 0 ? `${base} ${tf('inbox.guild_dissolved.lost', { n: lost })}` : base
    }
    default: return t('inbox.unknown')
  }
}
