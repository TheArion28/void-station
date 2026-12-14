import { useRef } from 'react'
import { useFrame } from '@react-three/fiber'
import type { Group } from 'three'

export type OutpostParams = {
  coreRadius: number
  coreHeight: number
  armCount: number
  armLength: number
  ringSpeed: number
}

const HULL = '#8a93a6'
const DARK = '#3b4252'
const ACCENT = '#4fd1c5'

export default function Outpost({ coreRadius, coreHeight, armCount, armLength, ringSpeed }: OutpostParams) {
  const rotor = useRef<Group>(null)

  useFrame((_, delta) => {
    if (rotor.current) rotor.current.rotation.y += delta * ringSpeed
  })

  const ringRadius = coreRadius + armLength + 0.4
  const angles = Array.from({ length: armCount }, (_, i) => (i / armCount) * Math.PI * 2)

  return (
    <group>
      {/* Noyau central */}
      <mesh>
        <cylinderGeometry args={[coreRadius, coreRadius, coreHeight, 32]} />
        <meshStandardMaterial color={HULL} metalness={0.6} roughness={0.4} />
      </mesh>

      {/* Coupole de commandement */}
      <mesh position={[0, coreHeight / 2, 0]}>
        <sphereGeometry args={[coreRadius, 32, 16, 0, Math.PI * 2, 0, Math.PI / 2]} />
        <meshStandardMaterial color={DARK} metalness={0.7} roughness={0.3} />
      </mesh>

      {/* Coeur du reacteur */}
      <mesh position={[0, -coreHeight / 2 - 0.3, 0]}>
        <sphereGeometry args={[coreRadius * 0.6, 32, 16]} />
        <meshStandardMaterial color={ACCENT} emissive={ACCENT} emissiveIntensity={1.5} />
      </mesh>

      {/* Antenne */}
      <mesh position={[0, coreHeight / 2 + coreRadius + 0.8, 0]}>
        <cylinderGeometry args={[0.04, 0.04, 1.6, 8]} />
        <meshStandardMaterial color={HULL} />
      </mesh>

      {/* Bras, modules et anneau en rotation */}
      <group ref={rotor}>
        {angles.map((angle) => (
          <group key={angle} rotation={[0, angle, 0]}>
            <mesh position={[coreRadius + armLength / 2, 0, 0]}>
              <boxGeometry args={[armLength, 0.3, 0.3]} />
              <meshStandardMaterial color={DARK} metalness={0.5} roughness={0.5} />
            </mesh>
            <mesh position={[ringRadius, 0, 0]}>
              <boxGeometry args={[0.8, 0.6, 0.8]} />
              <meshStandardMaterial color={HULL} metalness={0.6} roughness={0.4} />
            </mesh>
          </group>
        ))}
        <mesh rotation={[Math.PI / 2, 0, 0]}>
          <torusGeometry args={[ringRadius, 0.15, 16, 96]} />
          <meshStandardMaterial color={HULL} metalness={0.6} roughness={0.4} />
        </mesh>
      </group>
    </group>
  )
}