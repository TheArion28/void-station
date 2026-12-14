import { t } from '../i18n/t'
import type { StationId } from '../stations/types'

// Valeurs fictives greybox
const ENERGY = 100
const BATTERY = 100

function Gauge({ label, value }: { label: string; value: number }) {
  return (
    <div className="hud-item">
      <span className="hud-label">{label}</span>
      <div className="hud-bar" role="meter" aria-label={label} aria-valuemin={0} aria-valuemax={100} aria-valuenow={value}>
        <div className="hud-fill" style={{ width: `${value}%` }} />
      </div>
      <span className="hud-value">{value} %</span>
    </div>
  )
}

export default function Hud({ station }: { station: StationId }) {
  return (
    <header className="hud">
      <div className="hud-title">{t(station === 'citadel' ? 'hud.station.citadel' : 'hud.station.outpost')}</div>
      <div className="hud-row">
        <Gauge label={t('hud.energy')} value={ENERGY} />
        <Gauge label={t('hud.battery')} value={BATTERY} />
        <div className="hud-item">
          <span className="hud-label">{t(station === 'citadel' ? 'hud.dock' : 'hud.extractor')}</span>
          <span className="hud-value ok">{t(station === 'citadel' ? 'state.free' : 'state.active')}</span>
        </div>
        <div className="hud-item">
          <span className="hud-label">{t('hud.lighting')}</span>
          <span className="hud-value ok">{t('state.nominal')}</span>
        </div>
      </div>
    </header>
  )
}