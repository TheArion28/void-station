import type { HotspotInfo } from './Hotspot'
import { t } from '../i18n/t'

export const HOTSPOT_INFOS: Record<string, HotspotInfo> = {
  reactor: { id: 'reactor', title: t('panel.reactor.title'), status: t('state.nominal'), lines: [t('panel.reactor.l1'), t('panel.reactor.l2')] },
  extractor: { id: 'extractor', title: t('panel.extractor.title'), status: t('state.active'), lines: [t('panel.extractor.l1'), t('panel.extractor.l2')] },
  command: { id: 'command', title: t('panel.command.title'), status: t('state.online'), lines: [t('panel.command.l1'), t('panel.command.l2')] },
  core: { id: 'core', title: t('panel.core.title'), status: t('state.nominal'), lines: [t('panel.core.l1'), t('panel.core.l2')] },
  dock: { id: 'dock', title: t('panel.dock.title'), status: t('state.online'), lines: [t('panel.dock.l1'), t('panel.dock.l2')] },
  council: { id: 'council', title: t('panel.council.title'), status: t('state.standby'), lines: [t('panel.council.l1'), t('panel.council.l2')] },
}