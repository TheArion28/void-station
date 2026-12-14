import { useEffect, useState } from 'react'
import { Canvas } from '@react-three/fiber'
import { OrbitControls, PerspectiveCamera, Stars, Stats } from '@react-three/drei'
import Outpost from './stations/Outpost'
import Citadel from './stations/Citadel'
import { STATION_HOTSPOTS, type StationId } from './stations/types'
import Hud from './ui/Hud'
import Nova from './ui/Nova'
import StationSwitcher from './ui/StationSwitcher'
import ModuleList from './ui/ModuleList'
import Fallback2D from './ui/Fallback2D'
import { canUseWebGL } from './utils/webgl'
import AudioToggle from './ui/AudioToggle'
import { blip, setAmbienceStation } from './audio/ambience'

const VIEWS: Record<StationId, { position: [number, number, number]; maxDistance: number }> = {
  outpost: { position: [0, 2, 13], maxDistance: 40 },
  citadel: { position: [0, 6, 36], maxDistance: 90 },
}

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
  const view = VIEWS[station]

  return (
    <div className="viewport">
      {webgl ? (
        <Canvas dpr={[1, 1.5]} onPointerMissed={() => setSelected(null)}>
          <PerspectiveCamera key={`cam-${station}`} makeDefault position={view.position} fov={50} />
          <color attach="background" args={['#05060a']} />
          <ambientLight intensity={0.6} />
          <hemisphereLight args={['#9fb4ff', '#1a1d29', 0.8]} />
          <directionalLight position={[10, 8, 5]} intensity={2} />
          <directionalLight position={[-8, -4, -6]} intensity={0.6} color="#4fd1c5" />
          <Stars radius={150} depth={60} count={4000} factor={4} fade speed={0.5} />
          {station === 'outpost' ? (
            <Outpost selected={current} onSelect={select} />
          ) : (
            <Citadel selected={current} onSelect={select} />
          )}
          <OrbitControls key={`ctl-${station}`} makeDefault enableDamping minDistance={5} maxDistance={view.maxDistance} />
          <Stats />
        </Canvas>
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