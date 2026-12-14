import type { HotspotInfo } from './Hotspot'

export type StationId = 'outpost' | 'citadel'

export const STATION_HOTSPOTS: Record<StationId, string[]> = {
  outpost: ['reactor', 'extractor', 'command'],
  citadel: ['core', 'dock', 'council'],
}

export type StationProps = {
  selected: string | null
  onSelect: (id: string | null) => void
  infos: Record<string, HotspotInfo>
}
