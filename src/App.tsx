import { Suspense, lazy, useEffect, useState } from 'react'
import { STATION_HOTSPOTS, type StationId } from './stations/types'
import Hud from './ui/Hud'
import Nova from './ui/Nova'
import StationSwitcher from './ui/StationSwitcher'
import ModuleList from './ui/ModuleList'
import Fallback2D from './ui/Fallback2D'
import AudioToggle from './ui/AudioToggle'
import { canUseWebGL } from './utils/webgl'
import { t } from './i18n/t'
import { blip, setAmbienceStation } from './audio/ambience'

// Chargement differe : three.js n'est telecharge que si WebGL est disponible
const Scene3D = lazy(() => import('./scene/Scene3D'))

const FADE_MS = 350

export default function App() {
  const [webgl] = useState(canUseWebGL)
  const [station, setStation] = useState<StationId>('outpost')
  const [selected, setSelected] = useState<string | null>(null)
  const [fading, setFading] = useState(false)

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setSelected(null)
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [])

  useEffect(() => {
    setAmbienceStation(station)
  }, [station])

  const select = (id: string | null) => {
    if (id) blip()
    setSelected(id)
  }

  const switchTo = (next: StationId) => {
    if (next === station || fading) return
    setSelected(null)
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches
    if (reduce || !webgl) {
      setStation(next)
      return
    }
    setFading(true)
    window.setTimeout(() => {
      setStation(next)
      window.setTimeout(() => setFading(false), 50)
    }, FADE_MS)
  }

  const current = selected && STATION_HOTSPOTS[station].includes(selected) ? selected : null

  return (
    <div className="viewport">
      {webgl ? (
        <Suspense fallback={<div className="loading" role="status">{t('loading.station')}</div>}>
          <Scene3D station={station} selected={current} onSelect={select} />
        </Suspense>
      ) : (
        <Fallback2D selected={current} />
      )}
      <div className={fading ? 'fade on' : 'fade'} aria-hidden="true" />
      <StationSwitcher station={station} disabled={fading} onChange={switchTo} />
      <ModuleList station={station} selected={current} onSelect={select} />
      <AudioToggle />
      <Hud station={station} />
      <Nova station={station} selected={current} />
    </div>
  )
}