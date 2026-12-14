import { t, type StringId } from '../i18n/t'
import type { StationId } from '../stations/types'

const OPTIONS: { id: StationId; label: StringId }[] = [
  { id: 'outpost', label: 'switch.outpost' },
  { id: 'citadel', label: 'switch.citadel' },
]

type Props = {
  station: StationId
  disabled: boolean
  onChange: (next: StationId) => void
}

export default function StationSwitcher({ station, disabled, onChange }: Props) {
  return (
    <nav className="switcher" aria-label={t('switch.label')}>
      {OPTIONS.map((o) => (
        <button
          key={o.id}
          type="button"
          className={station === o.id ? 'switch-btn active' : 'switch-btn'}
          aria-pressed={station === o.id}
          disabled={disabled}
          onClick={() => onChange(o.id)}
        >
          {t(o.label)}
        </button>
      ))}
    </nav>
  )
}