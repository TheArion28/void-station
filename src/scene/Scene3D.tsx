import { Canvas } from '@react-three/fiber'
import { OrbitControls, PerspectiveCamera, Stars, Stats } from '@react-three/drei'
import Outpost from '../stations/Outpost'
import Citadel from '../stations/Citadel'
import type { HotspotInfo } from '../stations/Hotspot'
import type { StationId } from '../stations/types'

const VIEWS: Record<StationId, { position: [number, number, number]; maxDistance: number }> = {
  outpost: { position: [0, 2, 13], maxDistance: 40 },
  citadel: { position: [0, 6, 36], maxDistance: 90 },
}

type Props = {
  station: StationId
  selected: string | null
  onSelect: (id: string | null) => void
  infos: Record<string, HotspotInfo>
}

export default function Scene3D({ station, selected, onSelect, infos }: Props) {
  const view = VIEWS[station]

  return (
    <Canvas dpr={[1, 1.5]} onPointerMissed={() => onSelect(null)}>
      <PerspectiveCamera key={`cam-${station}`} makeDefault position={view.position} fov={50} />
      <color attach="background" args={['#05060a']} />
      <ambientLight intensity={0.6} />
      <hemisphereLight args={['#9fb4ff', '#1a1d29', 0.8]} />
      <directionalLight position={[10, 8, 5]} intensity={2} />
      <directionalLight position={[-8, -4, -6]} intensity={0.6} color="#4fd1c5" />
      <Stars radius={150} depth={60} count={4000} factor={4} fade speed={0.5} />
      {station === 'outpost' ? (
        <Outpost selected={selected} onSelect={onSelect} infos={infos} />
      ) : (
        <Citadel selected={selected} onSelect={onSelect} infos={infos} />
      )}
      <OrbitControls key={`ctl-${station}`} makeDefault enableDamping minDistance={5} maxDistance={view.maxDistance} />
      {import.meta.env.DEV && <Stats />}
    </Canvas>
  )
}
