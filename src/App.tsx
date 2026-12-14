import { useState } from 'react'
import { Canvas } from '@react-three/fiber'
import { OrbitControls, PerspectiveCamera, Stars, Stats } from '@react-three/drei'
import { useControls } from 'leva'
import Outpost from './stations/Outpost'
import Citadel from './stations/Citadel'
import { STATION_HOTSPOTS, type StationId } from './stations/types'
import Hud from './ui/Hud'
import Nova from './ui/Nova'

const VIEWS: Record<StationId, { position: [number, number, number]; maxDistance: number }> = {
  outpost: { position: [0, 2, 13], maxDistance: 40 },
  citadel: { position: [0, 6, 36], maxDistance: 90 },
}

export default function App() {
  const [selected, setSelected] = useState<string | null>(null)

  // Selecteur provisoire (remplace a l'etape 9)
  const { station: raw } = useControls('Scène', {
    station: { value: 'outpost', options: ['outpost', 'citadel'] },
  })
  const station: StationId = raw === 'citadel' ? 'citadel' : 'outpost'
  const current = selected && STATION_HOTSPOTS[station].includes(selected) ? selected : null
  const view = VIEWS[station]

  return (
    <div className="viewport">
      <Canvas dpr={[1, 1.5]} onPointerMissed={() => setSelected(null)}>
        <PerspectiveCamera key={`cam-${station}`} makeDefault position={view.position} fov={50} />
        <color attach="background" args={['#05060a']} />
        <ambientLight intensity={0.6} />
        <hemisphereLight args={['#9fb4ff', '#1a1d29', 0.8]} />
        <directionalLight position={[10, 8, 5]} intensity={2} />
        <directionalLight position={[-8, -4, -6]} intensity={0.6} color="#4fd1c5" />
        <Stars radius={150} depth={60} count={4000} factor={4} fade speed={0.5} />
        {station === 'outpost' ? (
          <Outpost selected={current} onSelect={setSelected} />
        ) : (
          <Citadel selected={current} onSelect={setSelected} />
        )}
        <OrbitControls key={`ctl-${station}`} makeDefault enableDamping minDistance={5} maxDistance={view.maxDistance} />
        <Stats />
      </Canvas>
      <Hud station={station} />
      <Nova station={station} selected={current} />
    </div>
  )
}