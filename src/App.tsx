import { useState } from 'react'
import { Canvas } from '@react-three/fiber'
import { OrbitControls, Stars, Stats } from '@react-three/drei'
import { useControls } from 'leva'
import Outpost from './stations/Outpost'
import Hud from './ui/Hud'
import Nova from './ui/Nova'

export default function App() {
  const [selected, setSelected] = useState<string | null>(null)

  const outpost = useControls('OUTPOST', {
    coreRadius: { value: 1.2, min: 0.6, max: 2.5, step: 0.1 },
    coreHeight: { value: 3, min: 1.5, max: 6, step: 0.1 },
    armCount: { value: 3, min: 2, max: 6, step: 1 },
    armLength: { value: 1.6, min: 0.8, max: 3, step: 0.1 },
    ringSpeed: { value: 0.1, min: 0, max: 0.5, step: 0.01 },
  })

  return (
    <div className="viewport">
      <Canvas camera={{ position: [0, 2, 13], fov: 50 }} dpr={[1, 1.5]} onPointerMissed={() => setSelected(null)}>
        <color attach="background" args={['#05060a']} />
        <ambientLight intensity={0.6} />
        <hemisphereLight args={['#9fb4ff', '#1a1d29', 0.8]} />
        <directionalLight position={[10, 8, 5]} intensity={2} />
        <directionalLight position={[-8, -4, -6]} intensity={0.6} color="#4fd1c5" />
        <Stars radius={150} depth={60} count={4000} factor={4} fade speed={0.5} />
        <Outpost {...outpost} selected={selected} onSelect={setSelected} />
        <OrbitControls enableDamping minDistance={5} maxDistance={40} />
        <Stats />
      </Canvas>
      <Hud />
      <Nova selected={selected} />
    </div>
  )
}