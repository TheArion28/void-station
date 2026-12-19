import type { GuildView, StationState } from '../api/client'
import type { StringId } from '../i18n/t'
import { t, tf } from '../i18n/t'
import type { HotspotInfo } from './Hotspot'

/** Contenu de démonstration (visiteur non connecté, station de guilde). */
export const HOTSPOT_INFOS: Record<string, HotspotInfo> = {
  reactor: { id: 'reactor', title: t('panel.reactor.title'), status: t('state.nominal'), lines: [t('panel.reactor.l1'), t('panel.reactor.l2')] },
  extractor: { id: 'extractor', title: t('panel.extractor.title'), status: t('state.active'), lines: [t('panel.extractor.l1'), t('panel.extractor.l2')] },
  command: { id: 'command', title: t('panel.command.title'), status: t('state.online'), lines: [t('panel.command.l1'), t('panel.command.l2')] },
  core: { id: 'core', title: t('panel.core.title'), status: t('state.nominal'), lines: [t('panel.core.l1'), t('panel.core.l2')] },
  dock: { id: 'dock', title: t('panel.dock.title'), status: t('state.online'), lines: [t('panel.dock.l1'), t('panel.dock.l2')] },
  council: { id: 'council', title: t('panel.council.title'), status: t('state.standby'), lines: [t('panel.council.l1'), t('panel.council.l2')] },
}

const RELAY: Record<StationState['relay']['state'], StringId> = {
  broken: 'relay.broken',
  repairing: 'relay.repairing',
  repaired: 'relay.repaired',
}

/** Panneaux holographiques : valeurs réelles de la station du joueur, sinon démonstration. */
export function buildInfos(game: StationState | null): Record<string, HotspotInfo> {
  if (!game) return HOTSPOT_INFOS
  const { relay, extractor, energy } = game
  const fault = energy.fault.ongoing

  const extractorStatus: StringId = extractor.active
    ? extractor.shed
      ? 'state.shed'
      : extractor.full
        ? 'state.paused'
        : 'state.active'
    : relay.state === 'repaired'
      ? 'state.ready'
      : 'state.locked'

  const reactorLines = [
    tf('panel.game.production', { n: energy.production }),
    tf('panel.game.demand', { n: energy.demand }),
    tf('panel.game.margin', { n: energy.margin }),
    tf('panel.game.battery', { n: energy.battery.percent }),
  ]
  if (fault) reactorLines.push(tf('panel.game.fault', { n: Math.max(1, Math.ceil(energy.fault.ends_in / 60)) }))

  return {
    ...HOTSPOT_INFOS,
    reactor: {
      id: 'reactor',
      title: t('panel.reactor.title'),
      status: t(fault ? 'state.degraded' : 'state.nominal'),
      lines: reactorLines,
    },
    extractor: {
      id: 'extractor',
      title: t('panel.extractor.title'),
      status: t(extractorStatus),
      lines: [
        tf('panel.game.rate', { n: extractor.rate_per_min }),
        tf('panel.game.metal', { n: game.metal, cap: game.capacity }),
      ],
    },
    command: {
      id: 'command',
      title: t('panel.command.title'),
      status: t('state.online'),
      lines: [tf('panel.game.relay', { state: t(RELAY[relay.state]) }), t('panel.command.l1')],
    },
  }
}

/**
 * Panneaux de la station de guilde (0.2-2) : valeurs réelles de la guilde pour un membre. Hors guilde, plus aucun chiffre de
 * démonstration : un simple aperçu (aucun stock ne doit pouvoir passer pour réel).
 */
export function buildCitadelInfos(view: GuildView | null): Record<string, HotspotInfo> {
  const g = view?.guild ?? null
  const c = view?.citadel ?? null
  if (!g || !c) {
    const preview = [t('citadel.preview')]
    return {
      ...HOTSPOT_INFOS,
      core: { id: 'core', title: t('panel.core.title'), status: t('hud.preview'), lines: preview },
      dock: { id: 'dock', title: t('panel.dock.title'), status: t('hud.preview'), lines: preview },
      council: { id: 'council', title: t('panel.council.title'), status: t('hud.preview'), lines: preview },
    }
  }
  return {
    ...HOTSPOT_INFOS,
    core: {
      id: 'core', title: t('panel.core.title'), status: t('state.online'),
      lines: [tf('citadel.stock.value', { n: c.metal, cap: c.capacity }), tf('panel.guild.contributors', { n: c.contributions.filter((m) => m.total > 0).length })],
    },
    dock: { id: 'dock', title: t('panel.dock.title'), status: t('state.standby'), lines: [t('panel.guild.later')] },
    council: {
      id: 'council', title: t('panel.council.title'), status: t('state.online'),
      lines: [tf('panel.guild.members', { n: g.members.length, max: g.max_members }), tf('panel.guild.name', { name: g.name })],
    },
  }
}
