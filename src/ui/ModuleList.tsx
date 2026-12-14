import { t } from '../i18n/t'
import { HOTSPOT_INFOS } from '../stations/infos'
import { STATION_HOTSPOTS, type StationId } from '../stations/types'

type Props = {
  station: StationId
  selected: string | null
  onSelect: (id: string | null) => void
}

export default function ModuleList({ station, selected, onSelect }: Props) {
  return (
    <nav className="modules" aria-label={t('modules.label')}>
      {STATION_HOTSPOTS[station].map((id) => (
        <button
          key={id}
          type="button"
          className={selected === id ? 'module-btn active' : 'module-btn'}
          aria-pressed={selected === id}
          onClick={() => onSelect(selected === id ? null : id)}
        >
          {HOTSPOT_INFOS[id].title}
        </button>
      ))}
    </nav>
  )
}