import { useRef } from 'react'
import { useFrame } from '@react-three/fiber'
import type { Group } from 'three'
import Hotspot, { type HotspotInfo } from './Hotspot'

export type OutpostParams = {
  coreRadius: number
  coreHeight: number
  armCount: number
  armLength: number
  ringSpeed: number
}

type Props = OutpostParams & {
  selected: string | null
  onSelect: (id: string | null) => void
}

const HULL = '#a3adbf'
const DARK = '#5a6275'
const ACCENT = '#4fd1c5'

// Donnees fictives greybox (scenario energie V1.5)
const INFOS: Record<'reactor' | 'extractor' | 'command', HotspotInfo> = {
  reactor: { id: 'reactor', title: 'Réacteur', status: 'Nominal', lines: ['Production : 100 %', 'Batterie : 100 %'] },
  extractor: { id: 'extractor', title: 'Extracteur', status: 'Actif', lines: ['Alimentation : réseau principal', 'Autonomie batterie : 1 h'] },
  command: { id: 'command', title: 'Commandement', status: 'En ligne', lines: ['N.O.V.A. : stade 1', 'Éclairage : actif'] },
}

export default function Outpost({ coreRadius, coreHeight, armCount, armLength, ringSpeed, selected, onSelect }: Props) {
  const rotor = useRef<Group>(null)

  useFrame((_, delta) => {
    if (rotor.current) rotor.current.rotation.y += delta * ringSpeed
  })

  const ringRadius = coreRadius + armLength + 0.4
  const angles = Array.from({ length: armCount }, (_, i) => (i / armCount) * Math.PI * 2)
  const bottom = -coreHeight / 2
  const drillX = -(coreRadius + 1)

  return (
    <group>
      {/* Noyau central */}
      <mesh>
        <cylinderGeometry args={[coreRadius, coreRadius, coreHeight, 32]} />
        <meshStandardMaterial color={HULL} metalness={0.3} roughness={0.5} />
      </mesh>

      {/* Coupole de commandement */}
      <mesh position={[0, coreHeight / 2, 0]}>
        <sphereGeometry args={[coreRadius, 32, 16, 0, Math.PI * 2, 0, Math.PI / 2]} />
        <meshStandardMaterial color={DARK} metalness={0.4} roughness={0.3} />
      </mesh>

      {/* Coeur du reacteur */}
      <mesh position={[0, bottom - 0.3, 0]}>
        <sphereGeometry args={[coreRadius * 0.6, 32, 16]} />
        <meshStandardMaterial color={ACCENT} emissive={ACCENT} emissiveIntensity={1.5} />
      </mesh>

      {/* Antenne */}
      <mesh position={[0, coreHeight / 2 + coreRadius + 0.8, 0]}>
        <cylinderGeometry args={[0.04, 0.04, 1.6, 8]} />
        <meshStandardMaterial color={HULL} />
      </mesh>

      {/* Extracteur : bras de forage fixe */}
      <mesh position={[-(coreRadius + 0.5), bottom + 0.2, 0]}>
        <boxGeometry args={[1, 0.25, 0.25]} />
        <meshStandardMaterial color={DARK} metalness={0.3} roughness={0.6} />
      </mesh>
      <mesh position={[drillX, bottom - 0.3, 0]} rotation={[Math.PI, 0, 0]}>
        <coneGeometry args={[0.35, 1, 16]} />
        <meshStandardMaterial color="#c9a227" metalness={0.3} roughness={0.5} />
      </mesh>

      {/* Bras, modules et anneau en rotation */}
      <group ref={rotor}>
        {angles.map((angle) => (
          <group key={angle} rotation={[0, angle, 0]}>
            <mesh position={[coreRadius + armLength / 2, 0, 0]}>
              <boxGeometry args={[armLength, 0.3, 0.3]} />
              <meshStandardMaterial color={DARK} metalness={0.3} roughness={0.6} />
            </mesh>
            <mesh position={[ringRadius, 0, 0]}>
              <boxGeometry args={[0.8, 0.6, 0.8]} />
              <meshStandardMaterial color={HULL} metalness={0.3} roughness={0.5} />
            </mesh>
          </group>
        ))}
        <mesh rotation={[Math.PI / 2, 0, 0]}>
          <torusGeometry args={[ringRadius, 0.15, 16, 96]} />
          <meshStandardMaterial color={HULL} metalness={0.3} roughness={0.5} />
        </mesh>
      </group>

      {/* Hotspots (fixes, hors rotation) */}
      <Hotspot info={INFOS.reactor} position={[coreRadius * 0.8, bottom - 0.3, 0]} active={selected === 'reactor'} onSelect={onSelect} />
      <Hotspot info={INFOS.extractor} position={[drillX, bottom - 1, 0]} active={selected === 'extractor'} onSelect={onSelect} />
      <Hotspot info={INFOS.command} position={[coreRadius * 0.75, coreHeight / 2 + coreRadius * 0.6, 0]} active={selected === 'command'} onSelect={onSelect} />
    </group>
  )
}