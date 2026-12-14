import { useRef } from 'react'
import { useFrame } from '@react-three/fiber'
import { useControls } from 'leva'
import type { Group } from 'three'
import Hotspot, { type HotspotInfo } from './Hotspot'
import type { StationProps } from './types'
import { t } from '../i18n/t'

const HULL = '#d9dde6'
const TRIM = '#8f96a8'
const GOLD = '#d4af37'
const CORE = '#6b8cff'

const INFOS: Record<'core' | 'dock' | 'council', HotspotInfo> = {
  core: { id: 'core', title: t('panel.core.title'), status: t('state.nominal'), lines: [t('panel.core.l1'), t('panel.core.l2')] },
  dock: { id: 'dock', title: t('panel.dock.title'), status: t('state.online'), lines: [t('panel.dock.l1'), t('panel.dock.l2')] },
  council: { id: 'council', title: t('panel.council.title'), status: t('state.standby'), lines: [t('panel.council.l1'), t('panel.council.l2')] },
}

function Ring({ y, radius, spokes, speed }: { y: number; radius: number; spokes: number; speed: number }) {
  const ref = useRef<Group>(null)
  useFrame((_, delta) => {
    if (ref.current) ref.current.rotation.y += delta * speed
  })
  const angles = Array.from({ length: spokes }, (_, i) => (i / spokes) * Math.PI * 2)

  return (
    <group ref={ref} position={[0, y, 0]}>
      <mesh rotation={[Math.PI / 2, 0, 0]}>
        <torusGeometry args={[radius, 0.35, 16, 128]} />
        <meshStandardMaterial color={HULL} metalness={0.3} roughness={0.4} />
      </mesh>
      {angles.map((angle) => (
        <group key={angle} rotation={[0, angle, 0]}>
          <mesh position={[radius / 2, 0, 0]}>
            <boxGeometry args={[radius, 0.25, 0.25]} />
            <meshStandardMaterial color={TRIM} metalness={0.3} roughness={0.5} />
          </mesh>
          <mesh position={[radius, 0.6, 0]}>
            <boxGeometry args={[1.2, 0.8, 1.2]} />
            <meshStandardMaterial color={HULL} metalness={0.3} roughness={0.4} />
          </mesh>
          <mesh position={[radius, 1.15, 0]}>
            <sphereGeometry args={[0.12, 8, 8]} />
            <meshStandardMaterial color={GOLD} emissive={GOLD} emissiveIntensity={2} />
          </mesh>
        </group>
      ))}
    </group>
  )
}

export default function Citadel({ selected, onSelect }: StationProps) {
  const { spireHeight, ringCount, ringSpacing, baseRadius, ringSpeed } = useControls('CITADEL', {
    spireHeight: { value: 14, min: 10, max: 20, step: 0.5 },
    ringCount: { value: 3, min: 2, max: 4, step: 1 },
    ringSpacing: { value: 3.5, min: 2, max: 5, step: 0.1 },
    baseRadius: { value: 5, min: 4, max: 8, step: 0.1 },
    ringSpeed: { value: 0.05, min: 0, max: 0.3, step: 0.01 },
  })

  const top = spireHeight / 2
  const bottom = -spireHeight / 2
  const rings = Array.from({ length: ringCount }, (_, i) => ({
    y: (i - (ringCount - 1) / 2) * ringSpacing,
    radius: baseRadius + (ringCount - 1 - i) * 2,
    speed: i % 2 === 0 ? ringSpeed : -ringSpeed,
  }))
  const docks = [0, 1, 2, 3].map((i) => (i * Math.PI) / 2)

  return (
    <group>
      {/* Fleche hexagonale */}
      <mesh>
        <cylinderGeometry args={[1.2, 2, spireHeight, 6]} />
        <meshStandardMaterial color={HULL} metalness={0.3} roughness={0.4} />
      </mesh>

      {/* Couronne du conseil */}
      <mesh position={[0, top + 1.5, 0]}>
        <coneGeometry args={[1.2, 3, 6]} />
        <meshStandardMaterial color={GOLD} metalness={0.5} roughness={0.3} />
      </mesh>

      {/* Socle massif */}
      <mesh position={[0, bottom - 0.75, 0]}>
        <cylinderGeometry args={[4, 3, 1.5, 6]} />
        <meshStandardMaterial color={TRIM} metalness={0.3} roughness={0.5} />
      </mesh>

      {/* Coeur bleu */}
      <mesh position={[0, bottom - 2.2, 0]}>
        <sphereGeometry args={[1.6, 32, 16]} />
        <meshStandardMaterial color={CORE} emissive={CORE} emissiveIntensity={1.5} />
      </mesh>

      {/* Pylones d'amarrage */}
      {docks.map((angle) => (
        <group key={angle} rotation={[0, angle, 0]} position={[0, bottom - 0.75, 0]}>
          <mesh position={[7, 0, 0]}>
            <boxGeometry args={[8, 0.5, 0.8]} />
            <meshStandardMaterial color={TRIM} metalness={0.3} roughness={0.5} />
          </mesh>
          <mesh position={[11, 0.4, 0]}>
            <sphereGeometry args={[0.2, 8, 8]} />
            <meshStandardMaterial color={GOLD} emissive={GOLD} emissiveIntensity={2} />
          </mesh>
        </group>
      ))}

      {/* Anneaux etages */}
      {rings.map((r, i) => (
        <Ring key={i} y={r.y} radius={r.radius} spokes={6} speed={r.speed} />
      ))}

      <Hotspot info={INFOS.core} position={[2.2, bottom - 2.2, 0]} active={selected === 'core'} onSelect={onSelect} />
      <Hotspot info={INFOS.dock} position={[11.5, bottom + 0.2, 0]} active={selected === 'dock'} onSelect={onSelect} />
      <Hotspot info={INFOS.council} position={[1.6, top + 2, 0]} active={selected === 'council'} onSelect={onSelect} />
    </group>
  )
}