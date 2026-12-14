import { Canvas } from '@react-three/fiber'
import { OrbitControls, Stars, Stats } from '@react-three/drei'

export default function App() {
  return (
    <div className="viewport">
      <Canvas camera={{ position: [0, 4, 12], fov: 50 }} dpr={[1, 1.5]}>
        <color attach="background" args={['#05060a']} />
        <ambientLight intensity={0.3} />
        <directionalLight position={[10, 8, 5]} intensity={1.5} />
        <Stars radius={150} depth={60} count={4000} factor={4} fade speed={0.5} />
        <mesh>
          <cylinderGeometry args={[1.2, 1.2, 3, 32]} />
          <meshStandardMaterial color="#8a93a6" metalness={0.6} roughness={0.4} />
        </mesh>
        <OrbitControls enableDamping minDistance={5} maxDistance={40} />
        <Stats />
      </Canvas>
    </div>
  )
}